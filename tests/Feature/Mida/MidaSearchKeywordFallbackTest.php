<?php

namespace Tests\Feature\Mida;

use App\Models\ManualArticle;
use App\Models\ManualArticleChunk;
use App\Models\MidaDataSource;
use App\Models\MidaDocument;
use App\Models\MidaExternalDocument;
use App\Models\MidaInternalDocument;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaExternalSearchService;
use App\Services\Mida\MidaInternalSearchService;
use App\Services\Mida\MidaKeywordSearch;
use App\Services\Mida\MidaKnowledgeService;
use App\Services\Mida\MidaManualService;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-101135 — when the Azure embeddings fail on the QUESTION, Mida's searches
 * fall back to a keyword search over the same chunks (same filters) instead of
 * an error, only with MIDA_SEARCH_KEYWORD_FALLBACK on. Off (default) = today.
 */
class MidaSearchKeywordFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const EMBEDDINGS = 'https://mida-embeddings.synthetic.test/*';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.mida.enabled' => true,
            'services.mida.azure.endpoint' => 'https://mida-embeddings.synthetic.test',
            'services.mida.azure.api_key' => 'synthetic-key',
            'services.mida.azure.embedding_deployment' => 'text-embedding-3-small',
            'services.mida.azure.api_version' => '2024-10-21',
            // No sleeps between 429 attempts in these tests.
            'services.mida.search_fallback.query_attempts' => 1,
        ]);
        $reporter = Mockery::mock(MidaErrorReporter::class);
        $reporter->shouldReceive('toolBreadcrumb');
        $reporter->shouldReceive('captureToolFailure');
        $this->app->instance(MidaErrorReporter::class, $reporter);
    }

    /** @return array<string, array{0: callable}> */
    public static function failures(): array
    {
        return [
            'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
            '5xx' => [fn () => Http::response(['error' => ['message' => 'synthetic outage']], 503)],
            'rate limit 429' => [fn () => Http::response(['error' => ['code' => '429']], 429, ['Retry-After' => '1'])],
        ];
    }

    public function test_the_default_without_env_is_off_and_keeps_todays_behaviour(): void
    {
        $this->assertFalse(config('services.mida.search_fallback.keyword'), 'default: no keyword fallback');
        $this->assertSame(60, config('services.mida.search_fallback.query_timeout'));
        $this->assertSame(0.5, config('services.mida.search_fallback.keyword_min_score'));
        $this->productDoc();
        Http::fake([self::EMBEDDINGS => Http::response([], 503)]);

        // The service throws as it always did, and the tool says it failed.
        try {
            app(MidaKnowledgeService::class)->search('período de carência do seguro de saúde');
            $this->fail('expected the embeddings failure to surface');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 503', $e->getMessage());
        }
        $result = $this->tool('search_product_docs', 'período de carência do seguro de saúde');
        $this->assertFalse($result['ok']);
        $this->assertArrayNotHasKey('search_mode', $this->decode($result));
    }

    #[DataProvider('failures')]
    public function test_product_docs_fall_back_to_keywords_when_the_embeddings_fail(callable $failure): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        $this->productDoc();
        Http::fake([self::EMBEDDINGS => $failure]);

        $result = $this->tool('search_product_docs', 'Qual é o período de carência do seguro de saúde?');

        $this->assertTrue($result['ok']);
        $data = $this->decode($result);
        $this->assertSame('keyword', $data['search_mode']);
        $this->assertSame(MidaKeywordSearch::NOTE, $data['search_note']);
        $this->assertSame(1, $data['returned']);
        $this->assertStringContainsString('carência', $data['passages'][0]['text']);
    }

    public function test_a_working_primary_never_takes_the_keyword_path(): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        $this->productDoc();
        Http::fake([self::EMBEDDINGS => Http::response(['data' => [['index' => 0, 'embedding' => [1.0, 0.0]]], 'usage' => ['prompt_tokens' => 3]])]);

        $result = $this->tool('search_product_docs', 'palavras que não aparecem em lado nenhum');

        $data = $this->decode($result);
        $this->assertTrue($result['ok']);
        $this->assertArrayNotHasKey('search_mode', $data, 'semantic answer: no keyword note');
        $this->assertSame(1, $data['returned'], 'the cosine match is returned even with no shared words');
        $this->assertArrayNotHasKey('match', app(MidaKnowledgeService::class)->search('palavras que não aparecem')[0]);
    }

    public function test_the_query_attempts_and_the_ingestion_stay_apart(): void
    {
        config(['services.mida.search_fallback.keyword' => true, 'services.mida.search_fallback.query_attempts' => 2]);
        $this->productDoc();
        Http::fakeSequence(self::EMBEDDINGS)
            ->push(['error' => []], 429, ['Retry-After' => '1'])
            ->push(['data' => [['index' => 0, 'embedding' => [1.0, 0.0]]]]);

        $results = app(MidaKnowledgeService::class)->search('carência');

        $this->assertArrayNotHasKey('match', $results[0], 'the second attempt answered: semantic');
        Http::assertSentCount(2);

        // Ingestion (embed()) never falls back: a failure still throws.
        Http::fake([self::EMBEDDINGS => Http::response([], 503)]);
        $this->expectException(RuntimeException::class);
        app(MidaEmbedder::class)->embed(['um excerto']);
    }

    public function test_the_manual_keeps_its_role_filter_and_the_tickets_never_fall_back(): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        $general = $this->manualArticle('pedir-ferias', 'Como pedir férias', 'Para pedir férias abra o calendário e escolha os dias.', true, []);
        $this->manualArticle('ferias-direcao', 'Aprovar férias da equipa', 'A direção aprova os pedidos de férias da equipa.', false, ['CEO']);
        Http::fake([self::EMBEDDINGS => Http::response([], 503)]);
        $manual = new MidaManualService(app(MidaEmbedder::class), new MidaDocumentChunker);

        $results = $manual->search('pedidos de férias', ['Consultant']);
        $this->assertSame([$general->slug], array_column($results, 'slug'), 'the CEO-only article stays out under keywords too');
        $this->assertSame('keyword', $results[0]['match']);

        // Tickets' auto-answer must tell an outage from missing documentation.
        $this->expectException(RuntimeException::class);
        $manual->search('pedidos de férias', ['Consultant'], 4, 0.5, throwOnFailure: true);
    }

    public function test_internal_docs_keep_the_enabled_source_filter(): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        $on = MidaDataSource::create(['key' => 'kw-on', 'name' => 'Regulamento interno', 'type' => 'internal_document', 'enabled' => true]);
        $off = MidaDataSource::create(['key' => 'kw-off', 'name' => 'Arquivo antigo', 'type' => 'internal_document', 'enabled' => false]);
        foreach ([[$on, 'Regulamento de comissões'], [$off, 'Regulamento antigo de comissões']] as [$source, $title]) {
            MidaInternalDocument::create(['source_id' => $source->id, 'title' => $title, 'filename' => 'r.pdf', 'path' => 'private/r.pdf',
                'checksum' => str_repeat('b', 64), 'status' => 'success', 'chunk_count' => 1])
                ->chunks()->create(['chunk_index' => 0, 'content' => 'As comissões pagam-se no mês seguinte.', 'embedding' => [1.0, 0.0]]);
        }
        Http::fake([self::EMBEDDINGS => Http::response([], 500)]);

        $results = app(MidaInternalSearchService::class)->search('quando se pagam as comissões');

        $this->assertSame(['Regulamento de comissões'], array_column($results, 'document'));
        $this->assertSame('keyword', $results[0]['match']);
        $data = $this->decode($this->tool('search_internal_docs', 'quando se pagam as comissões'));
        $this->assertSame('keyword', $data['search_mode']);
    }

    public function test_external_sources_fall_back_and_a_disabled_impic_stays_empty(): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        $this->externalDoc('asf', 'Norma sobre distribuição de seguros', 'https://www.asf.com.pt/kw.pdf');
        $this->externalDoc('impic', 'Orientação de mediação imobiliária', 'https://www.impic.pt/kw.pdf');
        Http::fake([self::EMBEDDINGS => Http::response([], 502)]);
        $service = app(MidaExternalSearchService::class);

        $asf = $service->search('asf', 'regras de distribuição de seguros');
        $this->assertSame(['https://www.asf.com.pt/kw.pdf'], array_column($asf, 'official_url'));
        $this->assertSame('keyword', $asf[0]['match']);

        MidaDataSource::bootstrapKnownSources();
        $impic = $service->search('impic', 'mediação imobiliária');
        $this->assertSame(['https://www.impic.pt/kw.pdf'], array_column($impic, 'official_url'));
        MidaDataSource::where('key', 'impic')->update(['enabled' => false]);
        $this->assertSame([], $service->search('impic', 'mediação imobiliária'), 'a disabled IMPIC stays out under keywords too');
    }

    public function test_the_dre_falls_back_and_stops_when_the_source_is_disabled(): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        MidaDataSource::bootstrapKnownSources();
        $document = \App\Models\MidaDreDocument::create(['source_key' => str_repeat('d', 64), 'publication_channel' => 'DRE', 'series' => 'I',
            'document_type' => 'Decreto-Lei', 'official_identifier' => 'Decreto-Lei n.º 1/2026', 'official_url' => 'https://files.diariodarepublica.pt/kw.pdf',
            'title' => 'Decreto-Lei n.º 1/2026', 'description' => 'Crédito à habitação', 'published_at' => '2026-01-05', 'checksum' => str_repeat('e', 64), 'chunk_count' => 1]);
        $document->chunks()->create(['chunk_index' => 0, 'heading' => 'Artigo 2.º', 'content' => 'Regras do crédito à habitação para consumidores.', 'token_estimate' => 9, 'embedding' => [1.0, 0.0]]);
        Http::fake([self::EMBEDDINGS => Http::response([], 504)]);
        $dre = app(\App\Services\Mida\MidaDreSearchService::class);

        $results = $dre->search('regras do crédito à habitação');
        $this->assertSame(['https://files.diariodarepublica.pt/kw.pdf'], array_column($results, 'official_url'));
        $this->assertSame('keyword', $results[0]['match']);
        $this->assertSame('keyword', $this->decode($this->tool('search_dre', 'regras do crédito à habitação'))['search_mode']);

        MidaDataSource::where('key', 'dre')->update(['enabled' => false]);
        $this->assertSame([], $dre->search('regras do crédito à habitação'));
    }

    public function test_keyword_scoring_ignores_accents_case_and_stopwords(): void
    {
        $this->assertSame(['periodo', 'carencia', 'seguro', 'saude'], MidaKeywordSearch::terms('Qual é o período de carência do seguro de saúde?'));
        $this->assertSame(1.0, MidaKeywordSearch::score('PERÍODO de carência', 'O periodo de CARENCIA é de 90 dias.'));
        $this->assertSame(1.0, MidaKeywordSearch::score('seguro', 'Os seguros de vida'), 'a term matches the start of a longer word');
        $this->assertSame(0.5, MidaKeywordSearch::score('carência franquia', 'Período de carência'));
        $this->assertSame(0.0, MidaKeywordSearch::score('de do da', 'de do da'), 'only stopwords: nothing to match');
    }

    public function test_a_question_with_only_stopwords_still_fails_as_before(): void
    {
        config(['services.mida.search_fallback.keyword' => true]);
        $this->productDoc();
        Http::fake([self::EMBEDDINGS => Http::response([], 503)]);

        $this->expectException(RuntimeException::class);
        app(MidaKnowledgeService::class)->search('o que é isso?');
    }

    // ------------------------------------------------------------------ helpers

    private function tool(string $name, string $query): array
    {
        return app(MidaToolRegistry::class)->execute($name, ['query' => $query], MidaEvalGrader::fakeUser('Consultant'));
    }

    private function decode(array $result): array
    {
        return json_decode((string) $result['content'], true) ?? [];
    }

    private function productDoc(): void
    {
        $document = MidaDocument::create(['slug' => 'ipc_kw_saude', 'title' => 'Seguro de Saúde Sintético', 'product' => 'Saúde Sintético',
            'doc_type' => 'CG', 'version' => 'V1', 'filename' => 'cg.pdf', 'chunk_count' => 1]);
        $document->chunks()->create(['chunk_index' => 0, 'heading' => 'ARTIGO 7.º - PERÍODO DE CARÊNCIA',
            'content' => 'O período de carência do seguro de saúde é de 90 dias a contar do início.', 'token_estimate' => 20, 'embedding' => [1.0, 0.0]]);
    }

    private function manualArticle(string $slug, string $title, string $body, bool $general, array $roles): ManualArticle
    {
        $article = ManualArticle::create(['slug' => $slug, 'title' => $title, 'category' => 'Geral', 'body' => $body,
            'status' => 'published', 'include_in_mida' => true, 'is_general' => $general]);
        foreach ($roles as $role) {
            $article->roles()->attach(\Spatie\Permission\Models\Role::findOrCreate($role, 'web')->id);
        }
        ManualArticleChunk::create(['article_id' => $article->id, 'chunk_index' => 0, 'content' => $body, 'token_estimate' => 10, 'embedding' => [1.0, 0.0]]);

        return $article;
    }

    private function externalDoc(string $source, string $title, string $url): void
    {
        $document = MidaExternalDocument::create(['source' => $source, 'source_key' => hash('sha256', $url),
            'institution' => strtoupper($source), 'official_url' => $url, 'title' => $title, 'published_at' => '2025-05-27',
            'document_type' => 'Norma', 'official_identifier' => 'Norma n.º 1/2025', 'checksum' => str_repeat('c', 64), 'chunk_count' => 1]);
        $document->chunks()->create(['chunk_index' => 0, 'content' => 'Texto oficial sintético: '.$title.'.', 'token_estimate' => 12, 'embedding' => [1.0, 0.0]]);
    }
}
