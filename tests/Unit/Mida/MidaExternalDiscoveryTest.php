<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\External\MidaAsfSource;
use App\Services\Mida\External\MidaBdpSource;
use App\Services\Mida\External\MidaExternalMetadata;
use App\Services\Mida\External\MidaImpicSource;
use App\Services\Mida\External\MidaOfficialHttpClient;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MidaExternalDiscoveryTest extends TestCase
{
    private MidaOfficialHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new MidaOfficialHttpClient;
    }

    public function test_asf_parser_accepts_only_regulatory_records_on_the_official_host(): void
    {
        $items = (new MidaAsfSource($this->http))->parseListing(
            file_get_contents(base_path('tests/Fixtures/external/asf-listing.html')),
            'https://www.asf.com.pt/regulação/empresas-de-seguros/regime-comportamental'
        );

        $this->assertCount(2, $items);
        $this->assertSame('2025-05-27', $items[0]['published_at']);
        $this->assertSame('Norma Regulamentar', $items[0]['document_type']);
        $this->assertSame('Norma Regulamentar n.º 4/2025-R', $items[0]['official_identifier']);
        $this->assertStringStartsWith('https://www.asf.com.pt/d/asset-library-', $items[0]['source_page_url']);
    }

    public function test_impic_parser_keeps_pdf_circulars_and_orientations_with_provenance(): void
    {
        $items = (new MidaImpicSource($this->http))->parseListing(
            file_get_contents(base_path('tests/Fixtures/external/impic-listing.html')),
            'https://www.impic.pt/impic/pt-pt/circulares-e-informacoes/circulares-informativas'
        );

        $this->assertCount(2, $items);
        $this->assertSame('impic', $items[0]['source']);
        $this->assertSame('2026-07-01', $items[0]['published_at']);
        $this->assertSame('Circular Informativa', $items[0]['document_type']);
        $this->assertSame('Instituto dos Mercados Públicos, do Imobiliário e da Construção', $items[0]['institution']);
    }

    public function test_bdp_parser_uses_only_official_bulletin_pages_or_pdfs(): void
    {
        $items = (new MidaBdpSource($this->http))->parseListing(
            file_get_contents(base_path('tests/Fixtures/external/bdp-listing.html')),
            'https://www.bportugal.pt/publicacoes'
        );

        $this->assertCount(2, $items);
        $this->assertSame('bdp', $items[0]['source']);
        $this->assertSame('Boletim Oficial', $items[0]['document_type']);
        $this->assertSame('10/2025', $items[0]['official_identifier']);
        $this->assertNull($items[0]['published_at'], 'The listing has no verified day, so no date may be invented.');
    }

    public function test_portuguese_dates_are_validated_not_guessed(): void
    {
        $this->assertSame('2026-02-27', MidaExternalMetadata::dateFromPortugueseTitle('Circular, de 27 de fevereiro de 2026'));
        $this->assertNull(MidaExternalMetadata::dateFromPortugueseTitle('Circular, de 31 de fevereiro de 2026'));
        $this->assertNull(MidaExternalMetadata::dateFromPortugueseTitle('Boletim n.º 9/2026'));
    }

    public function test_bdp_discovery_resolves_a_publication_page_to_its_official_pdf(): void
    {
        config(['services.mida.external.bdp.listing_url' => 'https://www.bportugal.pt/publicacoes']);
        Http::fake([
            'https://www.bportugal.pt/publicacoes' => Http::response(
                '<a href="/publicacao/boletim-oficial-no-102025">Boletim Oficial n.º 10/2025</a>'
            ),
            'https://www.bportugal.pt/publicacao/boletim-oficial-no-102025' => Http::response(
                file_get_contents(base_path('tests/Fixtures/external/bdp-publication.html'))
            ),
        ]);

        $item = (new MidaBdpSource($this->http))->discover(1)[0];

        $this->assertSame(
            'https://www.bportugal.pt/sites/default/files/documents/2025-10/BO_10_2025.pdf',
            $item['official_url']
        );
        $this->assertSame('https://www.bportugal.pt/publicacao/boletim-oficial-no-102025', $item['source_page_url']);
        $this->assertSame(
            hash('sha256', 'www.bportugal.pt/publicacao/boletim-oficial-no-102025'),
            $item['source_key']
        );
    }

    public function test_bdp_rejects_a_publication_page_without_an_official_pdf(): void
    {
        config(['services.mida.external.bdp.listing_url' => 'https://www.bportugal.pt/publicacoes']);
        Http::fake([
            'https://www.bportugal.pt/publicacoes' => Http::response(
                '<a href="/publicacao/boletim-oficial-no-102025">Boletim Oficial n.º 10/2025</a>'
            ),
            'https://www.bportugal.pt/publicacao/boletim-oficial-no-102025' => Http::response(
                '<a href="https://evil.test/boletim.pdf">PDF externo</a>'
            ),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não contém um PDF oficial válido');
        (new MidaBdpSource($this->http))->discover(1);
    }

    public function test_asf_source_key_ignores_volatile_query_parameters(): void
    {
        $source = new MidaAsfSource($this->http);

        $this->assertSame(
            $source->stableSourceKey('https://www.asf.com.pt/documents/d/site-asf/norma.pdf?t=1&version=2'),
            $source->stableSourceKey('https://www.asf.com.pt/documents/d/site-asf/norma.pdf?t=999&version=8')
        );
    }

    public function test_plural_document_type_labels_are_normalized_to_singular_types(): void
    {
        $this->assertSame('Orientação', MidaExternalMetadata::type('Orientações n.º 1/2026'));
        $this->assertSame('Recomendação', MidaExternalMetadata::type('Recomendações n.º 2/2026'));
        $this->assertSame('Norma Regulamentar', MidaExternalMetadata::type('Normas Regulamentares de 2026'));
    }
}
