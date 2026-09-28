<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDreDocument;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaDreFeedClient;
use App\Services\Mida\MidaDrePdfExtractor;
use App\Services\Mida\MidaDreSyncService;
use App\Services\Mida\MidaEmbedder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MidaDreSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_sync_persists_provenance_and_second_sync_skips_without_embedding(): void
    {
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetch')->twice()->with(1)->andReturn([$this->item()]);
        $feed->shouldReceive('downloadPdf')->twice()->andReturnUsing(fn () => $this->temporaryPdf());

        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->with(Mockery::type('string'), null)->andReturn([
            'text' => "Artigo 1.º\nO presente diploma contém uma norma suficientemente longa para ser indexada e pesquisada semanticamente.",
            'page_count' => 2,
        ]);

        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);

        $service = new MidaDreSyncService($feed, $extractor, new MidaDocumentChunker, $embedder);
        $first = $service->sync(1);
        $second = $service->sync(1);

        $this->assertSame(1, $first['ingested']);
        $this->assertSame(1, $second['skipped']);
        $document = MidaDreDocument::with('chunks')->sole();
        $this->assertSame($this->item()['title'], $document->title);
        $this->assertSame($this->item()['official_url'], $document->official_url);
        $this->assertSame('DRE', $document->publication_channel);
        $this->assertSame('II', $document->series);
        $this->assertSame('E', $document->part);
        $this->assertSame('Aviso', $document->document_type);
        $this->assertSame('Banco de Portugal', $document->origin_institution);
        $this->assertSame('DRE_PDF', $document->representation_type);
        $this->assertSame(['bdp_regulatory_act'], $document->relevance_categories);
        $this->assertSame('2026-09-21', $document->published_at->format('Y-m-d'));
        $this->assertCount(1, $document->chunks);
        $this->assertNotNull($document->last_seen_at);
    }

    public function test_dry_run_extracts_and_chunks_but_never_embeds_or_writes(): void
    {
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetch')->once()->andReturn([$this->item()]);
        $feed->shouldReceive('downloadPdf')->once()->andReturnUsing(fn () => $this->temporaryPdf());
        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->with(Mockery::type('string'), null)->andReturn([
            'text' => "Artigo 1.º\nTexto português suficientemente longo para originar um excerto no ensaio sem escrever na base de dados.",
            'page_count' => 1,
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');

        $summary = (new MidaDreSyncService($feed, $extractor, new MidaDocumentChunker, $embedder))->sync(1, true);

        $this->assertSame('dry-run', $summary['documents'][0]['status']);
        $this->assertSame(0, MidaDreDocument::count());
    }

    public function test_manifest_reuses_the_sync_pipeline_and_remains_idempotent(): void
    {
        $item = $this->item();
        $item['official_url'] = 'https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf';
        $item['representation_type'] = 'DRE_ELI_PDF';
        $item['source_key'] = hash('sha256', 'DRE|I|Lei n.º 83/2017|2017-08-18');
        $item['series'] = 'I';
        $item['part'] = null;
        $item['document_type'] = 'Lei';
        $item['official_identifier'] = 'Lei n.º 83/2017';
        $item['origin_institution'] = 'Assembleia da República';
        $item['relevance_categories'] = ['aml_cft'];
        $item['published_at'] = '2017-08-18';

        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetchManifest')->twice()->with('test-history', 1)->andReturn([$item]);
        $feed->shouldReceive('downloadPdf')->twice()->with($item['official_url'])->andReturnUsing(fn () => $this->temporaryPdf());
        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->with(Mockery::type('string'), 'Lei n.º 83/2017')->andReturn([
            'text' => "Artigo 1.º\nMedidas preventivas contra o branqueamento de capitais e o financiamento do terrorismo.",
            'page_count' => 65,
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);

        $service = new MidaDreSyncService($feed, $extractor, new MidaDocumentChunker, $embedder);
        $first = $service->sync(1, false, false, 'test-history');
        $second = $service->sync(1, false, false, 'test-history');

        $this->assertSame(1, $first['ingested']);
        $this->assertSame(1, $second['skipped']);
        $this->assertSame(1, MidaDreDocument::count());
        $this->assertSame('DRE_ELI_PDF', MidaDreDocument::sole()->representation_type);
    }

    public function test_manifest_dry_run_never_embeds_or_writes(): void
    {
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetchManifest')->once()->with('test-history', 1)->andReturn([$this->item()]);
        $feed->shouldReceive('downloadPdf')->once()->andReturnUsing(fn () => $this->temporaryPdf());
        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->with(Mockery::type('string'), null)->andReturn([
            'text' => "Artigo 1.º\nTexto suficientemente longo para validar o manifest sem persistência nem embeddings.",
            'page_count' => 1,
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');

        $summary = (new MidaDreSyncService($feed, $extractor, new MidaDocumentChunker, $embedder))
            ->sync(1, true, false, 'test-history');

        $this->assertSame('dry-run', $summary['documents'][0]['status']);
        $this->assertSame(0, MidaDreDocument::count());
    }

    private function item(): array
    {
        $url = 'https://files.diariodarepublica.pt/2s/2026/09/18300/0000200016.pdf';

        return [
            'publication_channel' => 'DRE',
            'series' => 'II',
            'part' => 'E',
            'document_type' => 'Aviso',
            'official_identifier' => 'Aviso do Banco de Portugal n.º 3/2026',
            'origin_institution' => 'Banco de Portugal',
            'representation_type' => 'DRE_PDF',
            'relevance_categories' => ['bdp_regulatory_act'],
            'title' => 'Aviso do Banco de Portugal n.º 3/2026 - Diário da República n.º 183/2026, Série II de 2026-09-21',
            'description' => 'Regulamenta deveres de informação das instituições de crédito.',
            'official_url' => $url,
            'source_key' => hash('sha256', $url),
            'published_at' => '2026-09-21',
        ];
    }

    private function temporaryPdf(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mida-dre-test-');
        file_put_contents($path, "%PDF-1.7\ntest fixture");

        return $path;
    }
}
