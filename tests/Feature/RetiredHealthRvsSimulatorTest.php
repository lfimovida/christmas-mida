<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * LF-100175 — o simulador de saúde estático (`saude-rvs`) foi retirado.
 *
 * Havia dois simuladores de saúde públicos. O que o site divulgava era o
 * estático: sem escolha de coberturas, com os nomes comerciais escritos à mão e
 * a ler `premioComercial` — 7,5 % abaixo do que o cliente paga. Fica só o
 * `/publico/simular/saude`, que tem a escolha e o Total corrigido.
 *
 * O QUE ESTE FICHEIRO TEM DE PROVAR, E PORQUÊ CADA METADE.
 *
 *   1. As moradas antigas NÃO dão 404. Estiveram no site, em campanhas e num
 *      email transaccional, por isso há marcadores e ligações por aí. O GET
 *      responde 301 (permanente, para o Google trocar a morada) e o POST
 *      responde 308 — que ao contrário do 301 obriga o cliente a repetir o
 *      POST com o mesmo corpo. Um 301 num POST vira GET e um separador ainda
 *      aberto com o bundle antigo perdia a simulação em silêncio.
 *
 *   2. CONTROLO POSITIVO: a página que fica continua a carregar E continua a
 *      ter a escolha de coberturas. Sem isto, uma alteração que partisse as
 *      DUAS páginas passava neste ficheiro a verde — «a antiga desapareceu»
 *      é verdade tanto quando se retira uma como quando se destroem as duas.
 */
class RetiredHealthRvsSimulatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O que se prova aqui é o encaminhamento, não o bundle: sem isto o
        // controlo positivo ficava vermelho por falta de `npm run build`.
        $this->withoutVite();
    }

    /** As quatro moradas retiradas → a morada que ficou. */
    public static function retiredUrls(): array
    {
        return [
            'GET público'       => ['get', '/publico/simular/saude-rvs', 301, '/publico/simular/saude'],
            'POST público'      => ['post', '/publico/simular/saude-rvs', 308, '/publico/simular/saude'],
            'GET autenticado'   => ['get', '/simular/saude-rvs', 301, '/simular/saude'],
            'POST autenticado'  => ['post', '/simular/saude-rvs', 308, '/simular/saude'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retiredUrls')]
    public function test_a_retired_url_redirects_instead_of_404(string $verb, string $url, int $status, string $target): void
    {
        $response = $this->call(strtoupper($verb), $url);

        $this->assertNotSame(404, $response->getStatusCode(), "{$url} deu 404 — um marcador antigo bate numa parede.");
        $response->assertStatus($status);
        $response->assertRedirect($target);
    }

    public function test_the_post_redirect_keeps_the_method_so_an_open_tab_still_gets_a_quote(): void
    {
        // 308, e não 301/302: o cliente tem de repetir o POST com o mesmo
        // corpo. Testado pelo código porque é exactamente o que distingue um
        // separador antigo que continua a simular de um que cai num GET vazio.
        foreach (['/publico/simular/saude-rvs', '/simular/saude-rvs'] as $url) {
            $this->post($url, ['policyHolderAge' => 47, 'amount' => 25000])
                ->assertStatus(308);
        }
    }

    public function test_the_retired_route_names_are_gone(): void
    {
        foreach ([
            'simulate.health.rvs',
            'simulate.health.rvs.public',
            'simulate-health-rvs',
            'simulate-health-rvs-public',
        ] as $name) {
            $this->assertNull(
                RouteFacade::getRoutes()->getByName($name),
                "a rota {$name} ainda existe — o ecrã estático não foi retirado.",
            );
        }
    }

    // ------------------------------------------------------ controlo positivo

    public function test_the_kept_public_page_still_loads(): void
    {
        $this->get('/publico/simular/saude')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Simulate/Index')
                ->where('type', 'health')
                ->where('isPublic', true));
    }

    public function test_the_kept_page_still_has_the_coverage_selection(): void
    {
        // A página carregar não chega: o defeito que se quer impedir é ficar
        // com a página certa esvaziada do que a torna a página certa.
        $result = file_get_contents(resource_path('js/Components/Simulator/SimulatorHealthResult.jsx'));

        $this->assertStringContainsString('<Checkbox', $result, 'as caixas de selecção das coberturas desapareceram.');
        $this->assertStringContainsString('onOptionalToggle', $result, 'o clique na cobertura já não muda nada.');
        $this->assertStringContainsString('selectedOptionals', $result, 'o preço já não conta as coberturas escolhidas.');

        $simulator = file_get_contents(resource_path('js/Components/Simulator/SimulatorHealth.jsx'));
        $this->assertStringContainsString('SimulatorHealthResult', $simulator, 'o simulador que ficou já não mostra o ecrã de resultados com selecção.');
    }

    public function test_nothing_in_the_front_end_still_points_at_the_retired_screen(): void
    {
        // A regressão realista é a ligação esquecida, não a rota esquecida: a
        // homepage e um email transaccional apontavam os dois para cá.
        $offenders = [];

        foreach ([resource_path('js'), resource_path('views')] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (! in_array($file->getExtension(), ['js', 'jsx', 'php'], true)) {
                    continue;
                }

                // `ziggy.js` é gerado a partir das rotas: se a rota morreu, ele
                // deixa de a ter na próxima geração, e não é aqui que se edita.
                if (str_ends_with($file->getPathname(), 'resources/js/ziggy.js')) {
                    continue;
                }

                foreach (file($file->getPathname()) as $n => $line) {
                    // Só ligações e referências de rota — os comentários que
                    // contam a história da página retirada podem (e devem)
                    // continuar a nomeá-la.
                    if (preg_match('/route\(["\']simulate\.health\.rvs|route\(["\']simulate-health-rvs|href=\{?["\'][^"\']*saude-rvs|url\(["\'][^"\']*saude-rvs/', $line)) {
                        $offenders[] = $file->getPathname() . ':' . ($n + 1) . ' — ' . trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, "ainda há ligações para o simulador retirado:\n" . implode("\n", $offenders));
    }

    public function test_the_homepage_health_buttons_point_at_the_kept_page(): void
    {
        $welcome = file_get_contents(resource_path('js/Pages/Welcome.jsx'));

        // Os dois botões «Simular» da secção de saúde da homepage — o sítio por
        // onde os clientes entravam no ecrã errado.
        $this->assertSame(
            2,
            substr_count($welcome, 'route("simulate.health.public")'),
            'a homepage devia ter exactamente as duas ligações de saúde para a página que ficou.',
        );
    }
}
