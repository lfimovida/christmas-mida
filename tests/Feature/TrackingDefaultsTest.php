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

    /** As três variáveis, nas três formas em que o PHP as expõe. */
    private const TRACKING_VARIABLES = ['GOOGLE_ADS_ID', 'META_PIXEL_ID', 'GOOGLE_ADS_CONVERSION_LABEL'];

    /**
     * Corre o callback como se as variáveis não existissem — que é o caso que
     * partiu (uma staging acabada de criar).
     *
     * Não basta o `<env … force="true"/>` do phpunit.xml: o PHPUnit escreve em
     * `putenv()` e em `$_ENV`, mas uma variável exportada na shell aparece
     * TAMBÉM em `$_SERVER`, e o repositório de ambiente do Laravel lê o
     * `$_SERVER` primeiro — provado nesta máquina: com GOOGLE_ADS_ID exportada,
     * `getenv()` devolvia o valor forçado e `Env::get()` devolvia o de
     * produção. E `Env::getRepository()->clear()` não ajuda, porque o
     * repositório por omissão é imutável. Daí limpar as três formas à mão.
     */
    private function withoutTrackingVariables(callable $callback): mixed
    {
        $saved = [];

        foreach (self::TRACKING_VARIABLES as $name) {
            $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }

        try {
            return $callback();
        } finally {
            foreach ($saved as $name => [$server, $env, $put]) {
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
                if ($env !== null) {
                    $_ENV[$name] = $env;
                }
                if ($put !== false) {
                    putenv("{$name}={$put}");
                }
            }
        }
    }

    /** O ficheiro de configuração avaliado agora, com o ambiente que o callback montar. */
    private function trackingConfig(): array
    {
        return require config_path('tracking.php');
    }

    public function test_without_the_variables_the_resolved_ids_are_empty(): void
    {
        $config = $this->withoutTrackingVariables(fn () => $this->trackingConfig());

        $this->assertSame('', (string) $config['google_ads_id']);
        $this->assertSame('', (string) $config['meta_pixel_id']);
        $this->assertSame('', (string) $config['google_ads_conversion_label']);
    }

    public function test_a_page_in_such_an_environment_publishes_no_tag_ids(): void
    {
        // A página servida com EXATAMENTE a configuração que um ambiente sem as
        // variáveis produz.
        config(['tracking' => $this->withoutTrackingVariables(fn () => $this->trackingConfig())]);

        $response = $this->get(route('cookies'))->assertOk();

        $response->assertSee('"googleAdsId":""', false);
        $response->assertSee('"metaPixelId":""', false);

        // Nenhum identificador de produção na página, venha ele de onde vier.
        // O "AW-" é curto de mais para ser procurado no documento todo (bastava
        // um "AW-" numa palavra qualquer para dar um falso positivo), por isso
        // é procurado na linha que publica os IDs; os outros dois são longos o
        // suficiente para valer a pena procurá-los em toda a página.
        preg_match('/window\.__lfTracking = [^\n]*/', $response->getContent(), $published);

        $this->assertNotEmpty($published, 'a página tem de publicar a linha do tracking');
        $this->assertStringNotContainsString('AW-', $published[0]);

        $response->assertDontSee('2216717332158595', false);
        $response->assertDontSee('WvvWCIiG', false);
    }
}
