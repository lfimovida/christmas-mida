<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaDreFeedClient;
use App\Services\Mida\MidaDreRelevancePolicy;
use App\Services\Mida\External\MidaOfficialHttpClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class MidaDreFeedClientTest extends TestCase
{
    private MidaDreFeedClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = new MidaDreFeedClient(new MidaDreRelevancePolicy);
    }

    public function test_it_parses_real_feed_fields_filters_and_deduplicates_before_applying_limit(): void
    {
        $xml = file_get_contents(base_path('tests/Fixtures/dre/serie1.xml'));
        $items = $this->client->parse($xml, 2);

        $this->assertCount(2, $items);
        $this->assertSame('Lei n.º 99/2026 - Diário da República, Série I de 2026-09-20', $items[0]['title']);
        $this->assertStringContainsString('intermediação de crédito', $items[0]['description']);
        $this->assertSame('2026-09-20', $items[0]['published_at']);
        $this->assertSame('https://files.diariodarepublica.pt/1s/2026/09/18200/0000100004.PDF', $items[0]['official_url']);
        $this->assertSame(['credit', 'consumer_protection'], $items[0]['relevance_categories']);
        $this->assertSame('Assembleia da República', $items[0]['origin_institution']);
        $this->assertSame('DRE_PDF', $items[0]['representation_type']);
        $this->assertSame('Decreto-Lei n.º 187/2026 - Diário da República, Série I de 2026-09-19', $items[1]['title']);
        $this->assertSame(['insurance'], $items[1]['relevance_categories']);
        $this->assertSame('DRE', $items[1]['publication_channel']);
        $this->assertSame('I', $items[1]['series']);
        $this->assertNull($items[1]['part']);
    }

    public function test_it_parses_series_two_part_e_and_keeps_only_regulatory_asf_and_bdp_acts(): void
    {
        $xml = file_get_contents(base_path('tests/Fixtures/dre/serie2-parte-e.xml'));
        $items = $this->client->parse($xml, 10, ['series' => 'II', 'part' => 'E']);

        $this->assertCount(2, $items);
        $this->assertSame('Autoridade de Supervisão de Seguros e Fundos de Pensões', $items[0]['origin_institution']);
        $this->assertSame('Norma Regulamentar', $items[0]['document_type']);
        $this->assertSame(['asf_regulatory_act'], $items[0]['relevance_categories']);
        $this->assertSame('Banco de Portugal', $items[1]['origin_institution']);
        $this->assertSame('Aviso', $items[1]['document_type']);
        $this->assertSame('II', $items[1]['series']);
        $this->assertSame('E', $items[1]['part']);
        $this->assertSame(['bdp_regulatory_act'], $items[1]['relevance_categories']);
        $this->assertStringStartsWith('Aviso do Banco de Portugal n.º 3/2020', $items[1]['official_identifier']);
    }

    public function test_fetch_combines_the_configured_series_one_and_series_two_part_e_feeds(): void
    {
        $seriesOne = 'https://files.diariodarepublica.pt/rss/serie1.xml';
        $seriesTwo = 'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml';
        config(['services.mida.dre.feeds' => [
            ['key' => 'series_i', 'url' => $seriesOne, 'series' => 'I', 'part' => null],
            ['key' => 'series_ii_e', 'url' => $seriesTwo, 'series' => 'II', 'part' => 'E'],
        ]]);
        Http::fake([
            $seriesOne => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie1.xml'))),
            $seriesTwo => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie2-parte-e.xml'))),
        ]);

        $items = $this->client->fetch(10);

        $this->assertCount(4, $items);
        $this->assertSame(['I', 'II'], array_values(array_unique(array_column($items, 'series'))));
        $this->assertContains('Autoridade de Supervisão de Seguros e Fundos de Pensões', array_column($items, 'origin_institution'));
        $this->assertContains('Banco de Portugal', array_column($items, 'origin_institution'));
    }

    private function fakeTwoFeeds(array $responses): void
    {
        config(['services.mida.dre.feeds' => [
            ['key' => 'series_i', 'url' => 'https://files.diariodarepublica.pt/rss/serie1.xml', 'series' => 'I', 'part' => null],
            ['key' => 'series_ii_e', 'url' => 'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml', 'series' => 'II', 'part' => 'E'],
        ]]);
        Http::fake($responses);
    }

    /** LF-100426 (3): one series down must not drop the one that answered. */
    public function test_a_feed_that_fails_does_not_drop_the_other_series(): void
    {
        Log::spy();
        $this->fakeTwoFeeds([
            'https://files.diariodarepublica.pt/rss/serie1.xml' => Http::response('', 500),
            'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml' => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie2-parte-e.xml'))),
        ]);

        $items = $this->client->fetch(10);

        $this->assertCount(2, $items);
        $this->assertSame(['II'], array_values(array_unique(array_column($items, 'series'))));
        Log::shouldHaveReceived('error')->once()
            ->withArgs(fn ($message, $context) => ($context['feed'] ?? null) === 'series_i');
    }

    public function test_a_feed_that_answers_garbage_is_isolated_like_one_that_is_down(): void
    {
        Log::spy();
        $this->fakeTwoFeeds([
            'https://files.diariodarepublica.pt/rss/serie1.xml' => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie1.xml'))),
            'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml' => Http::response('<rss><channel><item>'),
        ]);

        $items = $this->client->fetch(10);

        $this->assertNotEmpty($items);
        $this->assertSame(['I'], array_values(array_unique(array_column($items, 'series'))));
        Log::shouldHaveReceived('error')->once();
    }

    public function test_when_every_feed_fails_the_failure_still_surfaces(): void
    {
        Log::spy();
        $this->fakeTwoFeeds([
            'https://files.diariodarepublica.pt/rss/serie1.xml' => Http::response('', 500),
            'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml' => Http::response('', 503),
        ]);

        $this->expectException(RuntimeException::class);
        $this->client->fetch(10);
    }

    /** LF-100426 (4): the cap used to drop relevant acts without a trace. */
    public function test_acts_dropped_by_the_limit_are_logged_and_a_fitting_run_is_quiet(): void
    {
        Log::spy();
        $this->fakeTwoFeeds([
            'https://files.diariodarepublica.pt/rss/serie1.xml' => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie1.xml'))),
            'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml' => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie2-parte-e.xml'))),
        ]);

        $this->assertCount(4, $this->client->fetch(10));
        Log::shouldNotHaveReceived('warning');

        $this->assertCount(3, $this->client->fetch(3));
        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn ($message, $context) => $context === ['relevant' => 4, 'limit' => 3, 'dropped' => 1]);
    }

    /**
     * The DRE client sent no User-Agent at all, while the external-sources client sent
     * an honest one. An automated fetcher against a State site with no contactable
     * address is what an operator blocks on sight — and both clients must identify
     * themselves the same way, which is why the string lives in one place.
     */
    public function test_dre_requests_identify_themselves_like_the_other_official_sources(): void
    {
        $seriesOne = 'https://files.diariodarepublica.pt/rss/serie1.xml';
        config(['services.mida.dre.feeds' => [
            ['key' => 'series_i', 'url' => $seriesOne, 'series' => 'I', 'part' => null],
        ]]);
        Http::fake([
            $seriesOne => Http::response(file_get_contents(base_path('tests/Fixtures/dre/serie1.xml'))),
        ]);

        $this->client->fetch(10);

        Http::assertSent(fn ($request) => ($request->header('User-Agent')[0] ?? '') === MidaOfficialHttpClient::USER_AGENT);
    }

    public function test_it_rejects_non_pdf_non_series_one_and_insecure_urls(): void
    {
        $this->assertNull($this->client->normalizePdfUrl('https://files.diariodarepublica.pt/1s/a.jpg'));
        $this->assertSame(
            'https://files.diariodarepublica.pt/2s/a.pdf',
            $this->client->normalizePdfUrl('https://files.diariodarepublica.pt/2s/a.pdf', 'II')
        );
        $this->assertNull($this->client->normalizePdfUrl('https://files.diariodarepublica.pt/2s/a.pdf', 'I'));
        $this->assertNull($this->client->normalizePdfUrl('http://files.diariodarepublica.pt/1s/a.pdf'));
        $this->assertNull($this->client->normalizePdfUrl('https://evil.test/1s/a.pdf'));
    }

    public function test_it_accepts_only_the_explicit_series_one_eli_pdf_shape_and_exact_hosts(): void
    {
        $eli = 'https://data.dre.pt/eli/dec-lei/81-c/2017/07/07/p/dre/pt/pdf';

        $this->assertSame($eli, $this->client->normalizePdfUrl($eli, 'I'));
        $this->assertNull($this->client->normalizePdfUrl($eli, 'II'));
        $this->assertNull($this->client->normalizePdfUrl('http://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf', 'I'));
        $this->assertNull($this->client->normalizePdfUrl('https://data.dre.pt.evil.test/eli/lei/83/2017/08/18/p/dre/pt/pdf', 'I'));
        $this->assertNull($this->client->normalizePdfUrl('https://fake-data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf', 'I'));
        $this->assertNull($this->client->normalizePdfUrl('https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/html', 'I'));
        $this->assertNull($this->client->normalizePdfUrl('https://data.dre.pt/eli/aviso/1/2022/06/06/p/dre/pt/pdf', 'I'));
    }

    public function test_the_distribution_manifest_carries_the_insurance_distribution_regime(): void
    {
        // LF-101012: without it, «regras da ASF para a distribuição de seguros»
        // was answered with the only ASF acts indexed (DORA, pension funds).
        $items = $this->client->parseManifest(config('mida_dre_history.manifests.lf-distribution-2026-11'));

        $this->assertCount(1, $items);
        $this->assertStringContainsString('Lei n.º 7/2019', $items[0]['title']);
        $this->assertSame('https://data.dre.pt/eli/lei/7/2019/01/16/p/dre/pt/pdf', $items[0]['official_url']);
    }

    public function test_it_parses_a_curated_manifest_through_the_normal_policy_and_deduplicates_semantically(): void
    {
        $entry = [
            'series' => 'I',
            'part' => null,
            'title' => 'Lei n.º 83/2017 - Diário da República n.º 159/2017, Série I de 2017-08-18',
            'description' => 'Assembleia da República Estabelece medidas de combate ao branqueamento de capitais e ao financiamento do terrorismo.',
            'origin_institution' => 'Assembleia da República',
            'official_url' => 'https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf',
        ];

        $sameActViaLegacyPdf = array_merge($entry, [
            'official_url' => 'https://files.diariodarepublica.pt/1s/2017/08/15900/0478404848.pdf',
        ]);
        $items = $this->client->parseManifest([$entry, $sameActViaLegacyPdf]);

        $this->assertCount(1, $items);
        $this->assertSame(['aml_cft'], $items[0]['relevance_categories']);
        $this->assertSame('Assembleia da República', $items[0]['origin_institution']);
        $this->assertSame('DRE_ELI_PDF', $items[0]['representation_type']);
        $this->assertSame('DRE', $items[0]['publication_channel']);
    }

    public function test_specific_bdp_amendment_is_accepted_but_generic_or_irrelevant_notices_are_not(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<rss version="2.0"><channel>
<item>
<title>Aviso do Banco de Portugal n.º 3/2024 - Diário da República n.º 108/2024, Série II de 2024-06-05</title>
<description>Banco de Portugal Procede à alteração do Aviso do Banco de Portugal n.º 1/2022, de 6 de junho.</description>
<link>https://files.diariodarepublica.pt/2s/2024/06/108000000/0013400135.pdf</link>
</item>
<item>
<title>Aviso do Banco de Portugal n.º 9/2024 - Diário da República n.º 109/2024, Série II de 2024-06-06</title>
<description>Banco de Portugal Altera a composição de um júri interno.</description>
<link>https://files.diariodarepublica.pt/2s/2024/06/109000000/0013400135.pdf</link>
</item>
<item>
<title>Aviso n.º 999/2024 - Diário da República n.º 110/2024, Série II de 2024-06-07</title>
<description>Universidade Aberta Altera o aviso do Banco de Portugal apenas como citação académica.</description>
<link>https://files.diariodarepublica.pt/2s/2024/06/110000000/0013400135.pdf</link>
</item>
</channel></rss>
XML;

        $items = $this->client->parse($xml, 10, ['series' => 'II', 'part' => 'E']);

        $this->assertCount(1, $items);
        $this->assertStringStartsWith('Aviso do Banco de Portugal n.º 3/2024', $items[0]['title']);
        $this->assertSame(['bdp_regulatory_act'], $items[0]['relevance_categories']);
    }

    public function test_malformed_xml_is_reported(): void
    {
        $this->expectException(RuntimeException::class);
        $this->client->parse('<rss><channel><item>', 10);
    }

    public function test_external_entities_are_never_expanded(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<!DOCTYPE rss [<!ENTITY xxe SYSTEM "file:///definitely-not-readable-by-this-test">]>
<rss version="2.0"><channel><item>
<title>Lei n.º 1/2026 &xxe; Série I de 2026-09-21</title>
<description>Proteção do consumidor e contratos de crédito à habitação.</description>
<link>https://files.diariodarepublica.pt/1s/2026/09/a.pdf</link>
</item></channel></rss>
XML;

        $items = $this->client->parse($xml, 10);

        $this->assertCount(1, $items);
        $this->assertStringNotContainsString('definitely', $items[0]['title']);
    }

    public function test_redirects_to_an_untrusted_host_are_rejected_before_following_them(): void
    {
        Http::fake([
            'https://files.diariodarepublica.pt/rss/serie1.xml' => Http::response('', 302, [
                'Location' => 'https://evil.test/feed.xml',
            ]),
        ]);
        config(['services.mida.dre.feeds' => [[
            'key' => 'series_i',
            'url' => 'https://files.diariodarepublica.pt/rss/serie1.xml',
            'series' => 'I',
            'part' => null,
        ]]]);

        try {
            $this->client->fetch(1);
            $this->fail('The unsafe redirect should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não autorizado', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_eli_download_follows_only_a_safe_redirect_to_the_official_files_host(): void
    {
        $eli = 'https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf';
        $portal = 'https://diariodarepublica.pt/redirect/LinkELI.aspx?search=lei/83/2017/08/18/p/dre/pt/pdf';
        $pdf = 'https://files.diariodarepublica.pt/1s/2017/08/15900/0478404848.pdf';
        Http::fake([
            $eli => Http::response('', 301, ['Location' => $portal]),
            $portal => Http::response('', 301, ['Location' => $pdf]),
            $pdf => Http::response('%PDF-valid'),
        ]);

        $path = $this->client->downloadPdf($eli);

        try {
            $this->assertSame('%PDF-valid', file_get_contents($path));
            Http::assertSentCount(3);
        } finally {
            @unlink($path);
        }
    }

    public function test_eli_download_rejects_a_redirect_to_a_similar_but_false_host(): void
    {
        $eli = 'https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf';
        Http::fake([
            $eli => Http::response('', 302, [
                'Location' => 'https://files.diariodarepublica.pt.evil.test/1s/2017/08/15900/act.pdf',
            ]),
        ]);

        try {
            $this->client->downloadPdf($eli);
            $this->fail('The unsafe ELI redirect should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não autorizado', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_download_requires_a_pdf_signature_and_enforces_the_size_limit(): void
    {
        $url = 'https://files.diariodarepublica.pt/1s/2026/09/a.pdf';
        config(['services.mida.dre.max_pdf_bytes' => 8]);
        Http::fake([$url => Http::response('%PDF-content-too-long')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tamanho máximo');
        $this->client->downloadPdf($url);
    }
}
