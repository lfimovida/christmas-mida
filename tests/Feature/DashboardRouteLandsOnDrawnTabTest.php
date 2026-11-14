<?php

namespace Tests\Feature;

use App\Http\Middleware\DashboardAccess;
use App\Models\User;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1795 / LF-1796 / LF-1797 — nenhuma rota /painel responde 200 com uma
 * página em branco.
 *
 * O padrão dos três cartões: o servidor deixa um papel entrar numa rota do
 * painel (pelo DashboardAccess::ROUTE_ROLES ou porque a rota é SELF_SCOPED e
 * qualquer papel a abre) e responde 200 com `reference` = esse separador, mas o
 * painel desse papel (Pages/Dashboard/Index.jsx) não o desenha: o SuperAdmin
 * nos 8 separadores da empresa, a coordenação, a Financeira e a Gestora de
 * Crédito em /painel/leads (o cartão «Leads» da página inicial levava-as a uma
 * página em branco), o Marketing em /painel/leads (voltava a desenhar a página
 * dele).
 *
 * tests/fixtures/dashboard_panel_draws.json diz o que cada painel desenha, e o
 * tests/js/dashboardRouteDrawsPanel.test.mjs prova que o ficheiro bate com o
 * render real. Aqui a outra ponta: TODOS os papéis do RolesSeeder contra TODAS
 * as rotas do grupo; cada 200 com a página do painel tem de aterrar numa
 * reference da lista desse papel. Um redirect, um 403 ou um 404 são recusas e
 * não contam.
 */
class DashboardRouteLandsOnDrawnTabTest extends TestCase
{
    use RefreshDatabase;

    private array $draws;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);

        $this->draws = json_decode(
            file_get_contents(base_path('tests/fixtures/dashboard_panel_draws.json')),
            true,
            flags: JSON_THROW_ON_ERROR
        )['roles'];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_interno' => true, 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** @return list<string> */
    private function panelRoutes(): array
    {
        return array_values(array_filter(
            array_merge(DashboardAccess::SELF_SCOPED, array_keys(DashboardAccess::ROUTE_ROLES)),
            fn (string $name) => Route::has($name)
        ));
    }

    public function test_o_ficheiro_tem_todos_os_papeis_do_seeder(): void
    {
        $seeded = Role::query()->pluck('name')->sort()->values()->all();
        $listed = collect(array_keys($this->draws))->sort()->values()->all();

        $this->assertSame($seeded, $listed,
            'dashboard_panel_draws.json tem de listar exatamente os papéis do RolesSeeder.');
    }

    public function test_cada_200_do_painel_aterra_num_separador_que_o_painel_do_papel_desenha(): void
    {
        $routes = $this->panelRoutes();
        // Âncora: o grupo foi encontrado (uma lista vazia passava sem testar nada).
        $this->assertContains('dashboard.leads', $routes);
        $this->assertContains('dashboard.production', $routes);

        $blank = [];
        $landed = 0;

        foreach (array_keys($this->draws) as $role) {
            $user = $this->userWithRole($role);

            foreach ($routes as $name) {
                $params = $name === 'dashboard.wallets' ? ['mode' => 'god'] : [];
                $response = $this->actingAs($user)->get(route($name, $params));

                if ($response->getStatusCode() !== 200) {
                    continue;
                }

                $page = $response->viewData('page');
                if (($page['component'] ?? null) !== 'Dashboard/Index') {
                    continue;
                }

                $landed++;
                $reference = $page['props']['reference'] ?? null;
                if (! in_array($reference, $this->draws[$role], true)) {
                    $blank[] = "{$role} em {$name} (reference '{$reference}')";
                }
            }

            auth()->logout();
        }

        $this->assertGreaterThan(50, $landed, 'Poucas rotas responderam com o painel: o teste não está a testar.');
        $this->assertSame([], $blank,
            "Rotas do painel que respondem 200 num separador que o painel do papel não desenha (página em branco):\n  "
            .implode("\n  ", $blank));
    }

    /**
     * LF-1796: a página inicial da coordenação, da Financeira e da Super
     * Gestora de Crédito tem o cartão «Leads» (HomepageCardRouteCoherenceTest),
     * que abre /painel/leads. O painel delas desenha as Leads nessa rota (sem
     * separador novo), em vez da página em branco.
     */
    public function test_os_papeis_com_cartao_leads_veem_as_leads_em_painel_leads(): void
    {
        foreach (['Coordinator', 'NorthCoordinator', 'SouthCoordinator', 'FinancialDirector', 'CreditManager'] as $role) {
            $this->assertContains('leads', $this->draws[$role], "{$role}: o painel deixou de desenhar as Leads");

            $response = $this->actingAs($this->userWithRole($role))->get(route('dashboard.leads'))->assertOk();
            $page = $response->viewData('page');
            $this->assertSame('Dashboard/Index', $page['component'], $role);
            $this->assertSame('leads', $page['props']['reference'], $role);
            auth()->logout();
        }
    }

    /** LF-1797: o Marketing vê as Leads em /painel/leads (o cartão da página inicial leva-o lá). */
    public function test_o_marketing_ve_as_leads_em_painel_leads(): void
    {
        $this->assertContains('leads', $this->draws['MarketingDirector']);

        $response = $this->actingAs($this->userWithRole('MarketingDirector'))->get(route('dashboard.leads'))
            ->assertOk();
        $page = $response->viewData('page');
        $this->assertSame('Dashboard/Index', $page['component']);
        $this->assertSame('leads', $page['props']['reference']);
    }
}
