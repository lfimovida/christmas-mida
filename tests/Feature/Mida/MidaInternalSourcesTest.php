<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDataSource;
use App\Models\MidaDataSourceAudit;
use App\Models\MidaInternalDocument;
use App\Models\MidaInternalDocumentChunk;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaInternalDocumentService;
use App\Services\Mida\MidaInternalSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class MidaInternalSourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['services.mida.enabled' => true]);
    }

    private function source(): MidaDataSource
    {
        return MidaDataSource::create(['key' => (string) str()->uuid(), 'name' => 'Regulamentos Internos', 'type' => 'internal_document', 'enabled' => true]);
    }

    private function pdf(string $name = 'credito.pdf', string $contents = 'credito'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".$contents."\n%%EOF");
    }

    private function service(string $text = 'O prazo interno para revisão de crédito é de sete dias úteis, de acordo com o regulamento comercial.'): MidaInternalDocumentService
    {
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->andReturn(['text' => $text, 'page_count' => 1]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->andReturn([[1.0, 0.0]]);

        return new MidaInternalDocumentService($extractor, new MidaDocumentChunker, $embedder);
    }

    public function test_two_documents_in_one_source_are_private_indexed_and_cited(): void
    {
        $source = $this->source();
        $service = $this->service();
        $first = $service->upload($source, $this->pdf(), 'Regulamento de Crédito', 1);
        $second = $service->upload($source, $this->pdf('comercial.pdf', 'comercial'), 'Regulamento Comercial', 1);
        $this->assertSame(2, $source->documents()->count());
        $this->assertSame('success', $first->status);
        $this->assertSame(1, $first->chunk_count);
        $this->assertSame(hash('sha256', "%PDF-1.4\ncredito\n%%EOF"), $first->checksum);
        Storage::disk('private')->assertExists($first->path);
        $this->assertStringStartsWith('mida/internal/', $first->path);
        $this->assertNotNull($first->indexed_at);
        $this->assertSame('success', $source->fresh()->status);
        $this->assertNotNull($source->fresh()->last_success_at);
        $this->assertSame(2, MidaDataSourceAudit::where('action', 'document_uploaded')->count());
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);
        $results = (new MidaInternalSearchService($embedder))->search('prazo revisão');
        $this->assertCount(2, $results);
        $this->assertSame('Regulamentos Internos', $results[0]['source']);
        $this->assertSame($first->id, $results[0]['document_id']);
        $this->assertStringContainsString('Regulamento de Crédito', $results[0]['citation']);
        $this->assertStringContainsString('sete dias', $results[0]['excerpt']);
        $this->assertSame($second->source_id, $first->source_id);
    }

    public function test_disable_retains_chunks_and_reenable_searches_without_reindex(): void
    {
        $source = $this->source();
        $document = $this->service()->upload($source, $this->pdf(), null, 1);
        $source->update(['enabled' => false]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);
        $search = new MidaInternalSearchService($embedder);
        $this->assertSame([], $search->search('crédito'));
        $this->assertSame(1, $document->chunks()->count());
        $source->update(['enabled' => true]);
        $this->assertCount(1, $search->search('crédito'));
        $this->assertSame($document->indexed_at->toDateTimeString(), $document->fresh()->indexed_at->toDateTimeString());
    }

    public function test_identical_successful_upload_is_idempotent(): void
    {
        $source = $this->source();
        $service = $this->service();
        $first = $service->upload($source, $this->pdf(), null, 1);
        $second = $service->upload($source, $this->pdf(), null, 1);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $source->documents()->count());
        $this->assertSame(1, MidaInternalDocumentChunk::count());
        $this->assertSame('success', $source->fresh()->status);
    }

    public function test_removal_cleans_only_its_file_document_and_chunks(): void
    {
        $source = $this->source();
        $service = $this->service();
        $first = $service->upload($source, $this->pdf(), null, 1);
        $other = $service->upload($source, $this->pdf('other.pdf', 'other'), null, 1);
        $service->remove($first, 1);
        Storage::disk('private')->assertMissing($first->path);
        $this->assertNull(MidaInternalDocument::find($first->id));
        $this->assertSame(0, MidaInternalDocumentChunk::where('document_id', $first->id)->count());
        Storage::disk('private')->assertExists($other->path);
        $this->assertSame(1, $other->chunks()->count());
        $this->assertSame(1, MidaDataSourceAudit::where('action', 'document_removed')->count());
    }

    public function test_scan_is_recorded_as_nonprocessable_and_never_indexed(): void
    {
        $source = $this->source();
        $document = $this->service('')->upload($source, $this->pdf(), null, 1);
        $this->assertSame('failed', $document->status);
        $this->assertStringContainsString('OCR', $document->last_error);
        $this->assertSame(0, $document->chunks()->count());
        $this->assertSame('failed', $source->fresh()->status);
        $this->assertNull($source->fresh()->last_success_at);
    }

    public function test_processing_errors_do_not_expose_raw_exception(): void
    {
        $source = $this->source();
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andThrow(new \RuntimeException('api-key=secret-value /private/path stacktrace'));
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');
        $document = (new MidaInternalDocumentService($extractor, new MidaDocumentChunker, $embedder))->upload($source, $this->pdf(), null, 1);
        $this->assertSame('failed', $document->status);
        $this->assertStringNotContainsString('secret-value', $document->last_error);
        $this->assertStringNotContainsString('secret-value', $source->fresh()->last_error);
        $this->assertSame(0, $document->chunks()->count());
    }

    public function test_disabled_source_rejects_upload_before_storage_or_processing(): void
    {
        $source = $this->source();
        $source->update(['enabled' => false]);
        try {
            $this->service()->upload($source, $this->pdf(), null, 1);
            $this->fail('Disabled source accepted upload.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('document', $exception->errors());
        }
        $this->assertSame(0, MidaInternalDocument::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_wrong_mime_extension_and_oversized_files_are_rejected(): void
    {
        foreach ([UploadedFile::fake()->createWithContent('false.pdf', 'not a PDF'), $this->pdf('wrong.txt'), UploadedFile::fake()->create('large.pdf', 15361, 'application/pdf')] as $file) {
            try {
                $this->service()->upload($this->source(), $file, null, 1);
                $this->fail('Invalid file accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('document', $exception->errors());
            }
        }
        $this->assertSame(0, MidaInternalDocument::count());
    }

    public function test_disable_during_embedding_does_not_publish_chunks(): void
    {
        $source = $this->source();
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->andReturn(['text' => 'Texto suficientemente longo de regulamento interno para gerar um excerto de conhecimento.', 'page_count' => 1]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturnUsing(function () use ($source) {
            $source->update(['enabled' => false]);
            return [[1.0, 0.0]];
        });
        $document = (new MidaInternalDocumentService($extractor, new MidaDocumentChunker, $embedder))->upload($source, $this->pdf(), null, 1);
        $this->assertSame('failed', $document->status);
        $this->assertSame(0, $document->chunks()->count());
        $this->assertFalse($source->fresh()->enabled);
    }

    public function test_disable_during_query_embedding_is_respected(): void
    {
        $source = $this->source();
        $this->service()->upload($source, $this->pdf(), null, 1);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturnUsing(function () use ($source) {
            $source->update(['enabled' => false]);
            return [1.0, 0.0];
        });
        $this->assertSame([], (new MidaInternalSearchService($embedder))->search('regulamento'));
    }

    public function test_malformed_pdf_is_not_indexed_when_the_parser_rejects_it(): void
    {
        Process::fake(['*' => Process::result('', 'invalid PDF xref', 1)]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');
        $document = (new MidaInternalDocumentService(new MidaExternalPdfExtractor, new MidaDocumentChunker, $embedder))
            ->upload($this->source(), $this->pdf(), null, 1);
        $this->assertSame('failed', $document->status);
        $this->assertSame(0, $document->chunks()->count());
        $this->assertStringNotContainsString('xref', $document->last_error);
        Process::assertRan(fn ($process) => $process->timeout === 180 && in_array('-layout', $process->command));
    }

    public function test_document_removed_during_query_embedding_is_not_returned(): void
    {
        $service = $this->service();
        $document = $service->upload($this->source(), $this->pdf(), null, 1);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturnUsing(function () use ($service, $document) {
            $service->remove($document, 1);
            return [1.0, 0.0];
        });
        $this->assertSame([], (new MidaInternalSearchService($embedder))->search('regulamento'));
    }

    public function test_interrupted_document_can_be_removed_after_execution_lease_expires(): void
    {
        $document = $this->service()->upload($this->source(), $this->pdf(), null, 1);
        $document->update(['status' => 'running', 'last_attempt_at' => now()->subMinutes(61)]);
        $this->service()->remove($document, 1);
        $this->assertNull($document->fresh());
        Storage::disk('private')->assertMissing($document->path);
    }

    public function test_expired_document_removed_during_embedding_cannot_publish_orphan_chunks(): void
    {
        $source = $this->source();
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->andReturn(['text' => 'Regulamento interno suficientemente longo para produzir conteúdo pesquisável.', 'page_count' => 1]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $service = new MidaInternalDocumentService($extractor, new MidaDocumentChunker, $embedder);
        $embedder->shouldReceive('embed')->once()->andReturnUsing(function () use ($service) {
            $document = MidaInternalDocument::sole();
            $document->update(['last_attempt_at' => now()->subMinutes(61)]);
            $service->remove($document, 1);
            return [[1.0, 0.0]];
        });
        $service->upload($source, $this->pdf(), null, 1);
        $this->assertSame(0, MidaInternalDocument::count());
        $this->assertSame(0, MidaInternalDocumentChunk::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }
}
