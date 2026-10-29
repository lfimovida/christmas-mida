<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDataSource;
use App\Models\MidaDreDocument;
use App\Models\MidaDreDocumentChunk;
use App\Models\MidaExternalDocument;
use App\Models\MidaExternalDocumentChunk;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use App\Services\Mida\External\MidaExternalSource;
use App\Services\Mida\External\MidaExternalSourceRegistry;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaDreFeedClient;
use App\Services\Mida\MidaDreSearchService;
use App\Services\Mida\MidaDreSyncService;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaExternalDocumentSyncService;
use App\Services\Mida\MidaExternalSearchService;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaKnowledgeService;
use App\Services\Mida\MidaMemoryService;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MidaSourceGatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mida.enabled' => true]);
    }

    public function test_disabled_dre_sync_does_not_call_network_extractor_or_embedder(): void
    {
        MidaDataSource::where('key', 'dre')->update(['enabled' => false]);
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldNotReceive('fetch');
        $extractor = Mockery::mock(\App\Services\Mida\MidaDrePdfExtractor::class);
        $extractor->shouldNotReceive('extract');
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');

        $summary = (new MidaDreSyncService($feed, $extractor, new MidaDocumentChunker, $embedder))->sync();

        $this->assertSame('disabled', $summary['skipped_reason']);
    }

    public function test_disabled_impic_sync_does_not_call_provider_extractor_or_embedder(): void
    {
        MidaDataSource::where('key', 'impic')->update(['enabled' => false]);
        $provider = Mockery::mock(MidaExternalSource::class);
        $provider->shouldNotReceive('discover');
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldNotReceive('get');
        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldNotReceive('extract');
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embed');

        $summary = (new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder))->sync('impic');

        $this->assertSame('disabled', $summary['skipped_reason']);
    }

    public function test_disabled_dre_search_keeps_chunks_but_does_not_embed_or_return_them(): void
    {
        $document = MidaDreDocument::create(['source_key' => 'gate-test', 'title' => 'Gate test', 'official_url' => 'https://example.test/gate.pdf', 'published_at' => '2026-01-01', 'checksum' => str_repeat('a', 64), 'chunk_count' => 1]);
        MidaDreDocumentChunk::create(['document_id' => $document->id, 'chunk_index' => 0, 'content' => 'conteúdo', 'embedding' => [1.0, 0.0]]);
        MidaDataSource::where('key', 'dre')->update(['enabled' => false]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embedOne');
        $search = new MidaDreSearchService($embedder);

        $this->assertFalse($search->hasDocuments());
        $this->assertSame([], $search->search('conteúdo'));
        $this->assertDatabaseHas('mida_dre_document_chunks', ['id' => MidaDreDocumentChunk::first()->id]);
        MidaDataSource::where('key', 'dre')->update(['enabled' => true]);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);
        $this->assertNotEmpty($search->search('conteúdo'));
    }

    public function test_disabled_impic_search_keeps_chunks_but_does_not_embed_or_return_them(): void
    {
        $document = MidaExternalDocument::create(['source' => 'impic', 'source_key' => 'gate-test', 'institution' => 'IMPIC', 'title' => 'Gate test', 'official_url' => 'https://example.test/gate.pdf', 'published_at' => '2026-01-01', 'checksum' => str_repeat('a', 64), 'chunk_count' => 1]);
        MidaExternalDocumentChunk::create(['document_id' => $document->id, 'chunk_index' => 0, 'content' => 'conteúdo', 'embedding' => [1.0, 0.0]]);
        MidaDataSource::where('key', 'impic')->update(['enabled' => false]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embedOne');
        $search = new MidaExternalSearchService($embedder);

        $this->assertFalse($search->hasDocuments('impic'));
        $this->assertSame([], $search->search('impic', 'conteúdo'));
        $this->assertDatabaseHas('mida_external_document_chunks', ['id' => MidaExternalDocumentChunk::first()->id]);
        MidaDataSource::where('key', 'impic')->update(['enabled' => true]);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);
        $this->assertNotEmpty($search->search('impic', 'conteúdo'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fallbackSources')]
    public function test_dre_gate_is_respected_by_disabled_source_fallback(string $tool, string $label): void
    {
        MidaDataSource::where('key', 'dre')->update(['enabled' => false]);
        $external = Mockery::mock(MidaExternalSearchService::class);
        $external->shouldReceive('availability')->once()->with($tool === 'search_asf' ? 'asf' : 'bdp')->andReturn('no_corpus');
        $external->shouldNotReceive('search');
        $dreEmbedder = Mockery::mock(MidaEmbedder::class);
        $dreEmbedder->shouldNotReceive('embedOne');
        $dre = new MidaDreSearchService($dreEmbedder);
        $reporter = Mockery::mock(MidaErrorReporter::class);
        $reporter->shouldReceive('toolBreadcrumb')->once();
        $registry = new MidaToolRegistry(Mockery::mock(MidaKnowledgeService::class), $dre, $external, Mockery::mock(MidaMemoryService::class), $reporter);
        $user = new \App\Models\User;

        $result = $registry->execute($tool, ['query' => 'seguro', 'limit' => 3], $user);

        $this->assertFalse($result['ok']);
        $payload = json_decode($result['content'], true);
        $this->assertSame('unavailable', $payload['direct_source_status']);
        $this->assertSame('disabled', $payload['fallback_status']);
        $this->assertStringContainsString('Diário da República', $payload['error']);
        $this->assertStringContainsString('desativada', $payload['error']);
    }

    public static function fallbackSources(): array
    {
        return [['search_asf', 'ASF'], ['search_bdp', 'Banco de Portugal']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('officialSources')]
    public function test_disable_during_official_embedding_prevents_persistence(string $key): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mida-gate-');
        file_put_contents($path, "%PDF-1.4\nsynthetic");
        $item = ['source' => $key, 'source_key' => hash('sha256', $key), 'title' => 'Regra',
            'official_url' => 'https://example.test/rule.pdf', 'published_at' => '2026-01-01',
            'institution' => 'IMPIC', 'publication_channel' => 'DRE', 'series' => 'I',
            'part' => null, 'document_type' => 'Lei', 'official_identifier' => 'Lei 1/2026',
            'origin_institution' => null, 'representation_type' => 'DRE_PDF', 'relevance_categories' => []];
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturnUsing(function () use ($key) {
            MidaDataSource::where('key', $key)->update(['enabled' => false]);
            return [[1.0, 0.0]];
        });
        if ($key === 'dre') {
            $feed = Mockery::mock(MidaDreFeedClient::class);
            $feed->shouldReceive('fetch')->once()->andReturn([$item]);
            $feed->shouldReceive('downloadPdf')->once()->andReturn($path);
            $extractor = Mockery::mock(\App\Services\Mida\MidaDrePdfExtractor::class);
            $extractor->shouldReceive('extract')->once()->andReturn(['text' => 'Texto normativo suficientemente longo para testar o bloqueio da publicação depois de gerar embeddings.', 'page_count' => 1]);
            $summary = (new MidaDreSyncService($feed, $extractor, new MidaDocumentChunker, $embedder))->sync(1);
            $this->assertSame(0, MidaDreDocument::count());
            $this->assertSame(0, MidaDreDocumentChunk::count());
        } else {
            $provider = Mockery::mock(MidaExternalSource::class);
            $provider->shouldReceive('discover')->once()->andReturn([$item]);
            $provider->shouldReceive('downloadPdf')->once()->andReturn($path);
            $registry = Mockery::mock(MidaExternalSourceRegistry::class);
            $registry->shouldReceive('get')->once()->with('impic')->andReturn($provider);
            $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
            $extractor->shouldReceive('extract')->once()->andReturn(['text' => 'Texto normativo suficientemente longo para testar o bloqueio da publicação depois de gerar embeddings.', 'page_count' => 1]);
            $summary = (new MidaExternalDocumentSyncService($registry, $extractor, new MidaDocumentChunker, $embedder))->sync('impic');
            $this->assertSame(0, MidaExternalDocument::count());
            $this->assertSame(0, MidaExternalDocumentChunk::count());
        }
        $this->assertSame(0, $summary['ingested']);
        $this->assertSame(1, $summary['skipped']);
    }

    public static function officialSources(): array
    {
        return [['dre'], ['impic']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('officialSources')]
    public function test_disabled_command_does_not_start_sync(string $key): void
    {
        MidaDataSource::where('key', $key)->update(['enabled' => false]);
        $service = Mockery::mock($key === 'dre' ? MidaDreSyncService::class : MidaExternalDocumentSyncService::class);
        $service->shouldNotReceive('sync');
        $this->app->instance($key === 'dre' ? MidaDreSyncService::class : MidaExternalDocumentSyncService::class, $service);
        $this->artisan('mida:sync-'.$key)->assertSuccessful();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fallbackSources')]
    public function test_asf_bdp_commands_keep_their_original_blocked_provider_behavior(string $tool, string $label): void
    {
        $key = $tool === 'search_asf' ? 'asf' : 'bdp';
        $service = Mockery::mock(MidaExternalDocumentSyncService::class);
        $service->shouldReceive('sync')->once()->with($key, 5, false, false)
            ->andThrow(new \App\Services\Mida\External\MidaOfficialSourceBlocked('Acesso bloqueado na origem.'));
        $this->app->instance(MidaExternalDocumentSyncService::class, $service);
        $this->artisan('mida:sync-'.$key)->expectsOutput('Acesso bloqueado na origem.')->assertFailed();
    }
}
