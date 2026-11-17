<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDataSource;
use App\Models\MidaDreDocument;
use App\Models\MidaExternalDocument;
use App\Models\MidaInternalDocument;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

class MidaSourceWordingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mida.enabled' => true]);
        $reporter = Mockery::mock(MidaErrorReporter::class);
        $reporter->shouldReceive('toolBreadcrumb');
        $this->app->instance(MidaErrorReporter::class, $reporter);
    }

    private function payload(string $tool): array
    {
        $result = app(MidaToolRegistry::class)->execute($tool, ['query' => 'regulamento'], MidaEvalGrader::fakeUser('Consultant'));
        return json_decode($result['content'], true);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('officialSources')]
    public function test_official_source_status_comes_from_persisted_state_and_keeps_existing_content(string $key): void
    {
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);
        $this->app->instance(MidaEmbedder::class, $embedder);
        $source = MidaDataSource::where('key', $key)->firstOrFail();
        $this->assertSame('no_corpus', $this->payload('search_'.$key)['status']);
        $source->update(['enabled' => false]);
        $disabled = $this->payload('search_'.$key);
        $this->assertSame('disabled', $disabled['status']);
        $this->assertStringContainsString('desativada', $disabled['error']);
        $this->assertStringNotContainsString('carregada', $disabled['error']);
        $document = $key === 'dre' ? MidaDreDocument::create([
            'source_key' => 'wording', 'title' => 'Regulamento', 'official_url' => 'https://example.test/reg.pdf',
            'published_at' => '2026-01-01', 'checksum' => str_repeat('a', 64), 'chunk_count' => 1,
        ]) : MidaExternalDocument::create([
            'source' => 'impic', 'source_key' => 'wording', 'institution' => 'IMPIC', 'title' => 'Regulamento',
            'official_url' => 'https://example.test/reg.pdf', 'checksum' => str_repeat('a', 64), 'chunk_count' => 1,
        ]);
        $document->chunks()->create(['chunk_index' => 0, 'content' => 'Texto oficial', 'embedding' => [1.0, 0.0]]);
        $this->assertSame('disabled', $this->payload('search_'.$key)['status']);
        $source->update(['enabled' => true]);
        $success = $this->payload('search_'.$key);
        $this->assertSame('success', $success['status']);
        $this->assertSame('Regulamento', $success['passages'][0]['title']);
    }

    public static function officialSources(): array
    {
        return [['dre'], ['impic']];
    }

    public function test_internal_disabled_no_corpus_no_matches_and_success_are_distinct(): void
    {
        $source = MidaDataSource::create(['key' => 'wording', 'name' => 'Regulamento interno', 'type' => 'internal_document', 'enabled' => false]);
        $this->assertSame('disabled', $this->payload('search_internal_docs')['status']);
        $this->assertSame(['Regulamento interno'], $this->payload('search_internal_docs')['disabled_sources']);
        $source->update(['enabled' => true]);
        $this->assertSame('no_corpus', $this->payload('search_internal_docs')['status']);
        $document = MidaInternalDocument::create([
            'source_id' => $source->id, 'title' => 'Regulamento Interno', 'filename' => 'reg.pdf', 'path' => 'private/reg.pdf',
            'checksum' => str_repeat('a', 64), 'status' => 'success', 'chunk_count' => 1,
        ]);
        $document->chunks()->create(['chunk_index' => 0, 'content' => 'Agenda semanal', 'embedding' => [1.0, 0.0]]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->twice()->andReturn([0.0, 1.0], [1.0, 0.0]);
        $this->app->instance(MidaEmbedder::class, $embedder);
        $this->assertSame('no_matches', $this->payload('search_internal_docs')['status']);
        $this->assertSame('success', $this->payload('search_internal_docs')['status']);
        $source->update(['enabled' => false]);
        $this->assertSame('disabled', $this->payload('search_internal_docs')['status']);
        $this->assertSame(1, $document->chunks()->count());
    }
}
