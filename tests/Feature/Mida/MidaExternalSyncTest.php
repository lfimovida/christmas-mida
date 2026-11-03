<?php

namespace Tests\Feature\Mida;

use App\Models\MidaExternalDocument;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use App\Services\Mida\External\MidaExternalSource;
use App\Services\Mida\External\MidaExternalSourceRegistry;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaExternalDocumentSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class MidaExternalSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_sync_persists_all_provenance_and_second_sync_is_idempotent(): void
    {
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->twice()->with(1)->andReturn([$this->item()]);
        $source->shouldReceive('downloadPdf')->twice()->andReturnUsing(fn () => $this->temporaryPdf());
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->twice()->with('asf')->andReturn($source);

        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn([
            'text' => "Artigo 1.º\nA presente norma contém informação oficial suficientemente longa para indexação sem perder a proveniência.",
            'page_count' => 3,
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);

        $service = new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder);
        $first = $service->sync('asf', 1);
        $second = $service->sync('asf', 1);

        $this->assertSame(1, $first['ingested']);
        $this->assertSame(1, $second['skipped']);
        $document = MidaExternalDocument::with('chunks')->sole();
        $this->assertSame('asf', $document->source);
        $this->assertSame('Autoridade de Supervisão de Seguros e Fundos de Pensões', $document->institution);
        $this->assertSame('Norma Regulamentar', $document->document_type);
        $this->assertSame('Norma Regulamentar n.º 4/2025-R', $document->official_identifier);
        $this->assertSame('2025-05-27', $document->published_at->format('Y-m-d'));
        $this->assertCount(1, $document->chunks);
    }

    public function test_dry_run_never_embeds_or_writes(): void
    {
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->once()->andReturn([$this->item()]);
        $source->shouldReceive('downloadPdf')->once()->andReturnUsing(fn () => $this->temporaryPdf());
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->once()->andReturn($source);
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn([
            'text' => "Artigo 1.º\nConteúdo oficial suficientemente longo para produzir um excerto durante a simulação sem escrita.",
            'page_count' => 1,
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');

        $summary = (new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder))
            ->sync('asf', 1, true);

        $this->assertSame('dry-run', $summary['documents'][0]['status']);
        $this->assertSame(0, MidaExternalDocument::count());
    }

    public function test_changed_document_replaces_chunks_and_force_reindexes_an_unchanged_document(): void
    {
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->times(3)->andReturn([$this->item()]);
        $source->shouldReceive('downloadPdf')->times(3)->andReturnUsing(function () {
            static $call = 0;
            $call++;

            return $this->temporaryPdf($call === 1 ? 'version-one' : 'version-two');
        });
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->times(3)->andReturn($source);
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->times(3)->andReturnUsing(function () {
            static $call = 0;
            $call++;

            return [
                'text' => "Artigo {$call}.º\nVersão {$call} do conteúdo oficial suficientemente longa para ser indexada e substituir o excerto anterior.",
                'page_count' => $call,
            ];
        });
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->times(3)->andReturn([[1.0, 0.0]]);
        $service = new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder);

        $first = $service->sync('asf', 1);
        $changed = $service->sync('asf', 1);
        $forced = $service->sync('asf', 1, false, true);

        $this->assertSame(1, $first['ingested']);
        $this->assertSame(1, $changed['ingested']);
        $this->assertSame(1, $forced['ingested']);
        $document = MidaExternalDocument::with('chunks')->sole();
        $this->assertSame(3, $document->page_count);
        $this->assertStringContainsString('Versão 3', $document->chunks->sole()->content);
    }

    public function test_embedding_failure_preserves_the_previous_document_and_chunks(): void
    {
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->twice()->andReturn([$this->item()]);
        $source->shouldReceive('downloadPdf')->twice()->andReturnUsing(function () {
            static $call = 0;

            return $this->temporaryPdf(++$call === 1 ? 'stable' : 'changed');
        });
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->twice()->andReturn($source);
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->twice()->andReturn(
            ['text' => "Artigo 1.º\nConteúdo original suficientemente longo para persistir como excerto oficial indexado.", 'page_count' => 1],
            ['text' => "Artigo 2.º\nConteúdo novo suficientemente longo que não deve substituir o anterior após a falha.", 'page_count' => 2],
        );
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);
        $embedder->shouldReceive('embed')->once()->andThrow(new RuntimeException('embedding indisponível'));
        $service = new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder);

        $service->sync('asf', 1);
        $failed = $service->sync('asf', 1);

        $this->assertSame(1, $failed['failed']);
        $document = MidaExternalDocument::with('chunks')->sole();
        $this->assertSame(1, $document->page_count);
        $this->assertStringContainsString('Conteúdo original', $document->chunks->sole()->content);
    }

    public function test_failure_of_one_document_does_not_prevent_another_from_being_ingested(): void
    {
        $first = $this->item();
        $second = $this->item();
        $second['source_key'] = str_repeat('c', 64);
        $second['official_url'] = 'https://www.asf.com.pt/documents/second.pdf';
        $second['title'] = 'Norma Regulamentar n.º 5/2025-R';
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->once()->andReturn([$first, $second]);
        $source->shouldReceive('downloadPdf')->once()->with($first['official_url'])->andThrow(new RuntimeException('download falhou'));
        $source->shouldReceive('downloadPdf')->once()->with($second['official_url'])->andReturnUsing(fn () => $this->temporaryPdf('second'));
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->once()->andReturn($source);
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn([
            'text' => "Artigo 1.º\nSegundo documento oficial suficientemente longo para confirmar que o lote continua.",
            'page_count' => 1,
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);

        $summary = (new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder))
            ->sync('asf', 2);

        $this->assertSame(1, $summary['failed']);
        $this->assertSame(1, $summary['ingested']);
        $this->assertSame('Norma Regulamentar n.º 5/2025-R', MidaExternalDocument::sole()->title);
    }

    /** #844 — a partial OCR is stored but never taken as read: the next sync tries again. */
    public function test_a_partially_read_document_is_not_skipped_by_the_next_sync(): void
    {
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->twice()->with(1)->andReturn([$this->item()]);
        $source->shouldReceive('downloadPdf')->twice()->andReturnUsing(fn () => $this->temporaryPdf('scanned'));
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->twice()->with('asf')->andReturn($source);
        $text = "Artigo 1.º\nA presente norma contém informação oficial suficientemente longa para indexação sem perder a proveniência.";
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->twice()->andReturn(
            ['text' => $text, 'page_count' => 30, 'complete' => false],
            ['text' => $text, 'page_count' => 35, 'complete' => true],
        );
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->twice()->andReturn([[1.0, 0.0]]);
        $checksum = hash('sha256', "%PDF-1.7\nscanned");

        $service = new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder);
        $this->assertSame(1, $service->sync('asf', 1)['ingested']);
        $this->assertNotSame($checksum, MidaExternalDocument::sole()->checksum, 'a partial read is not stored as the file checksum');

        $second = $service->sync('asf', 1);
        $this->assertSame(1, $second['ingested'], 'the next sync reads it again');
        $this->assertSame(0, $second['skipped']);
        $this->assertSame($checksum, MidaExternalDocument::sole()->checksum);
        $this->assertSame(35, MidaExternalDocument::sole()->page_count);
    }

    private function item(): array
    {
        $url = 'https://www.asf.com.pt/documents/norma.pdf';

        return [
            'source' => 'asf',
            'institution' => 'Autoridade de Supervisão de Seguros e Fundos de Pensões',
            'title' => 'Norma Regulamentar n.º 4/2025-R, de 27 de maio',
            'description' => 'Distribuição de seguros.',
            'published_at' => '2025-05-27',
            'document_type' => 'Norma Regulamentar',
            'official_identifier' => 'Norma Regulamentar n.º 4/2025-R',
            'official_url' => $url,
            'source_page_url' => 'https://www.asf.com.pt/d/asset-library/norma',
            'source_key' => hash('sha256', $url),
        ];
    }

    private function temporaryPdf(string $content = 'test'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mida-asf-test-');
        file_put_contents($path, "%PDF-1.7\n{$content}");

        return $path;
    }
}
