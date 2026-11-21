<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaPlatformLinks;
use Tests\TestCase;

/** LF-100940 — DEV round 8: «https://lfseguros.pt/manual/processos-de-credito» on 7 answers. */
class MidaPlatformLinksTest extends TestCase
{
    private const APP = 'https://lf.outsmartis.dev';

    public function test_a_manual_link_on_an_invented_host_becomes_the_platform_link(): void
    {
        $this->assertSame(
            'Fonte: [Processos de Crédito](/manual/processos-de-credito)',
            MidaPlatformLinks::relativize('Fonte: [Processos de Crédito](https://lfseguros.pt/manual/processos-de-credito)', self::APP)
        );
        $this->assertSame('Veja /manual/comissoes.', MidaPlatformLinks::relativize('Veja http://www.lfseguros.pt:8080/manual/comissoes.', self::APP));
        $this->assertSame('[Manual](/manual)', MidaPlatformLinks::relativize('[Manual](https://exemplo.pt/manual)', self::APP));
    }

    public function test_official_sources_the_platform_itself_and_relative_links_stay(): void
    {
        foreach ([
            '[DRE - Aviso n.º 1/2022](https://files.diariodarepublica.pt/2s/2022/06/109000000/0009100152.pdf)',
            '[Comissões](/manual/comissoes)',
            'https://lf.outsmartis.dev/manual/comissoes',
            'https://www.bportugal.pt/manualidades/x',
            'https://www.asf.com.pt/manual-do-consumidor',
        ] as $text) {
            $this->assertSame($text, MidaPlatformLinks::relativize($text, self::APP), $text);
        }
    }

    public function test_without_an_app_url_every_absolute_manual_link_is_made_relative(): void
    {
        $this->assertSame('(/manual/x)', MidaPlatformLinks::relativize('(https://lf.outsmartis.dev/manual/x)', ''));
    }
}
