<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1135 — um ambiente que não define as variáveis de tracking não pode
 * acabar a reportar para a conta REAL do Google Ads.
 *
 * Os valores por omissão de `config/tracking.php` eram os IDs de produção, com
 * o argumento de que assim "nenhum ambiente precisa de mudar nada". Só que um
 * valor por omissão aplica-se exatamente onde a variável FALTA — uma staging
 * acabada de criar, uma cópia local — que é onde as tags de produção não podem
 * estar. Na lf-mida, que não define nenhuma das três, o browser foi buscar o
 * gtag.js do contentor de produção e a configuração do pixel real.
 *
 * Este teste corre sem `GOOGLE_ADS_ID`, `META_PIXEL_ID` e
 * `GOOGLE_ADS_CONVERSION_LABEL` definidos — que é o caso que partiu.
 */
class TrackingDefaultsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_without_the_variables_the_resolved_ids_are_empty(): void
    {
        $this->assertSame('', (string) config('tracking.google_ads_id'));
        $this->assertSame('', (string) config('tracking.meta_pixel_id'));
        $this->assertSame('', (string) config('tracking.google_ads_conversion_label'));
    }

    public function test_a_page_in_such_an_environment_publishes_no_tag_ids(): void
    {
        $response = $this->get(route('cookies'))->assertOk();

        $response->assertSee('"googleAdsId":""', false);
        $response->assertSee('"metaPixelId":""', false);

        // Nenhum identificador de produção na página, venha ele de onde vier.
        $response->assertDontSee('AW-', false);
        $response->assertDontSee('2216717332158595', false);
        $response->assertDontSee('WvvWCIiG', false);
    }
}
