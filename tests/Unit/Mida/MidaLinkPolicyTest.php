<?php

namespace Tests\Unit\Mida;

use App\Support\MidaLinkPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** LF-100882 — the destinations a link in a Mida answer may keep (same rule as midaLinkHref in the browser). */
class MidaLinkPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://lf.example.pt']);
    }

    public static function allowed(): array
    {
        return array_map(fn ($u) => [$u], [
            '/processos/detalhe/1', '/imobiliario/12?tab=docs',
            'https://lf.example.pt/processos/detalhe/1',
            'https://files.diariodarepublica.pt/1s/2026/09/a.pdf', 'http://www.impic.pt/lista', 'HTTPS://WWW.ASF.COM.PT/x',
            'https://www.bportugal.pt/x?y=1', 'https://www.lfimovida.pt/contactos',
            'https://data.dre.pt/eli/dec-lei/79/2026/03/17/p/dre/pt/pdf', 'https://bpstat.bportugal.pt/serie/12345',
        ]);
    }

    public static function refused(): array
    {
        return array_map(fn ($u) => [$u], [
            'https://attacker.invalid/?d=123456789', '//attacker.invalid/y', '/\\attacker.invalid/y', '\\\\attacker.invalid\\y',
            'https://lfimovida.pt.attacker.invalid/a', 'https://lfimovida.pt@attacker.invalid/b', 'https://user:pw@www.impic.pt/x',
            'https://www.impic.pt:8443/x', 'http://lf.example.pt/x', 'https://lf.example.pt:8443/x', 'mailto:geral@lfimovida.pt',
            'javascript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', 'ftp://www.impic.pt/x', 'https://www.impic.pt/a b',
            "https://www.impic.pt/a\n", ' /processos/1', '',
        ]);
    }

    #[DataProvider('allowed')]
    public function test_allows(string $url): void
    {
        $this->assertTrue(MidaLinkPolicy::allows($url), $url);
    }

    #[DataProvider('refused')]
    public function test_refuses(string $url): void
    {
        $this->assertFalse(MidaLinkPolicy::allows($url), json_encode($url));
    }

    public function test_non_strings_are_refused(): void
    {
        $this->assertFalse(MidaLinkPolicy::allows(null));
        $this->assertFalse(MidaLinkPolicy::allows(['/x']));
    }
}
