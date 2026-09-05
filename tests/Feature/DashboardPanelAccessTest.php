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
use Tests\TestCase;

/**
 * LF-100124 — controlo de papel do grupo de rotas /painel/*.
 *
 * Antes desta correção o grupo tinha UM middleware, e não era de autorização:
 * o interruptor "em breve" (DASHBOARDS_AVAILABLE). Com o flag ligado — o valor
 * normal — qualquer utilizador autenticado escrevia /painel/producao na barra
 * de endereço e recebia HTTP 200 com a produção, as carteiras, os pagamentos e
 * as despesas de TODA a empresa. Só 4 das 15 rotas verificavam alguma coisa, e
 * de dentro do controlador.
 *
 * A matriz abaixo corre TODAS as 15 rotas do grupo contra TODOS os papéis do
 * RolesSeeder, e não uma amostra. Um papel fora da audiência de uma rota tem
 * de levar 403; um papel dentro dela tem de receber a página.
 */
class DashboardPanelAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Todas as rotas do grupo, com a audiência pretendida.
     *
     * `null` = sem gate de papel porque o payload já é filtrado pelo
     * utilizador que o pede (ver DashboardAccess::SELF_SCOPED).
     */
    private const MATRIX = [
        'dashboard' => null,
        'dashboard.leads' => null,
        'dashboard.charges' => null,
        'dashboard.analyse' => ['CEO', 'SuperAdmin', 'AdministrativeCoordinator'],
        'dashboard.contracts' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],
        'dashboard.team' => ['CEO', 'TeamDirector', 'JuniorDistrictDirector', 'AdministrativeCoordinator'],
        'dashboard.ddjs' => ['CEO', 'Coordinator', 'NationalCoordinator'],
        'dashboard.des' => ['CEO', 'Coordinator', 'NationalCoordinator'],
        'dashboard.cs' => ['CEO', 'Coordinator', 'NationalCoordinator'],
        'dashboard.payments' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.expenses' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.total' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.credit' => ['CEO', 'SuperAdmin', 'CreditManager'],
        'dashboard.wallets' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.production' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator'],
    ];

    /**
     * Os papéis a testar — todos os do RolesSeeder menos 'Inactive', que não
     * chega a ter sessão. Cada rota é corrida contra todos eles.
     */
    private const ROLES = [
        'SuperAdmin',
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        'FinancialDirector',
        'OperationsDirector',
        'AdministrativeCoordinator',
        'MarketingDirector',
        'CEO',
        'AcademyDirector',
        'Trainer',
        'Trainee',
        'CreditManager',
        'CreditTeamManager',
        'NorthCoordinator',
        'SouthCoordinator',
        'RealEstateManager',
        'RealEstateAgent',
    ];

    /** @var array<string,User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);

        foreach (self::ROLES as $role) {
            // can_access_insurance é o default da coluna (true); passa-se à mão
            // porque o modelo acabado de criar não recarrega defaults da BD e
            // /painel/cobrancas devolve 404 a contas sem acesso a seguros.
            $user = User::factory()->create([
                'is_interno' => true,
                'can_access_insurance' => true,
            ]);
            $user->assignRole($role);
            $this->users[$role] = $user;
        }
    }

    /**
     * Rede de segurança: uma rota nova no grupo /painel/* tem de aparecer
     * nesta matriz. Foi a falta de "recusa por omissão" que criou o furo.
     */
    public function test_a_matriz_cobre_todas_as_rotas_do_grupo_painel(): void
    {
        $group = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => $route->uri() === 'painel' || str_starts_with($route->uri(), 'painel/'))
            ->map(fn ($route) => $route->getName())
            ->values()
            ->sort()
            ->all();

        $this->assertSame(
            collect(array_keys(self::MATRIX))->sort()->values()->all(),
            collect($group)->values()->all(),
            'Há rotas em /painel/* que esta matriz não cobre (ou vice-versa).'
        );

        // E o mapa do middleware tem de coincidir com a matriz.
        $gated = collect(self::MATRIX)->filter()->keys()->sort()->values()->all();
        $this->assertSame(
            $gated,
            collect(array_keys(DashboardAccess::ROUTE_ROLES))->sort()->values()->all()
        );
        $this->assertSame(
            collect(self::MATRIX)->filter(fn ($v) => $v === null)->keys()->sort()->values()->all(),
            collect(DashboardAccess::SELF_SCOPED)->sort()->values()->all()
        );
    }

    /**
     * O furo em si: cada rota company-wide recusa todos os papéis de fora da
     * sua audiência — o Consultant, o Formando e a Gestora de Crédito
     * incluídos.
     */
    public function test_cada_rota_company_wide_recusa_quem_esta_fora_da_audiencia(): void
    {
        foreach (self::MATRIX as $name => $allowed) {
            if ($allowed === null) {
                continue;
            }

            foreach (self::ROLES as $role) {
                if (in_array($role, $allowed, true)) {
                    continue;
                }

                $response = $this->actingAs($this->users[$role])->get(route($name));

                $response->assertStatus(403);
                $this->assertSame(
                    403,
                    $response->getStatusCode(),
                    "{$role} devia levar 403 em {$name}."
                );
            }
        }
    }

    /** E deixa entrar quem lá pertence. */
    public function test_cada_rota_company_wide_aceita_quem_pertence_a_audiencia(): void
    {
        foreach (self::MATRIX as $name => $allowed) {
            if ($allowed === null) {
                continue;
            }

            foreach ($allowed as $role) {
                $response = $this->actingAs($this->users[$role])->get(route($name));

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    "{$role} devia ver {$name} (recebeu {$response->getStatusCode()})."
                );
            }
        }
    }

    /**
     * As três rotas cujo payload já é filtrado pelo utilizador ficam abertas —
     * bloqueá-las partia acesso legítimo sem fechar nada. Nenhum papel leva
     * 403 nelas. (/painel redireciona alguns papéis para o seu separador de
     * aterragem, por isso aceita-se 200 ou 302 — nunca 403.)
     */
    public function test_rotas_com_dados_ja_filtrados_ficam_abertas_a_todos_os_papeis(): void
    {
        foreach (self::MATRIX as $name => $allowed) {
            if ($allowed !== null) {
                continue;
            }

            foreach (self::ROLES as $role) {
                $response = $this->actingAs($this->users[$role])->get(route($name));

                $this->assertContains(
                    $response->getStatusCode(),
                    [200, 302],
                    "{$role} não devia ser recusado em {$name} (recebeu {$response->getStatusCode()})."
                );
            }
        }
    }

    /**
     * O detalhe que fazia perder tempo a quem testava: a exposição dependia do
     * valor de DASHBOARDS_AVAILABLE. Com a variável vazia (a armadilha do
     * LF-100120) o Consultant era mandado para o "em breve" e o furo parecia
     * não existir; com ela ligada, recebia 200. Agora leva 403 nas duas.
     *
     * @dataProvider dashboardsAvailableValues
     */
    public function test_a_recusa_nao_depende_do_flag_dashboards_available(string $flag): void
    {
        putenv("DASHBOARDS_AVAILABLE={$flag}");
        $_ENV['DASHBOARDS_AVAILABLE'] = $flag;
        $_SERVER['DASHBOARDS_AVAILABLE'] = $flag;

        try {
            foreach (['dashboard.production', 'dashboard.total', 'dashboard.wallets', 'dashboard.payments', 'dashboard.expenses', 'dashboard.contracts'] as $name) {
                $this->actingAs($this->users['Consultant'])
                    ->get(route($name))
                    ->assertStatus(403);
            }
        } finally {
            putenv('DASHBOARDS_AVAILABLE');
            unset($_ENV['DASHBOARDS_AVAILABLE'], $_SERVER['DASHBOARDS_AVAILABLE']);
        }
    }

    public static function dashboardsAvailableValues(): array
    {
        return [
            'flag ligado' => ['true'],
            'flag vazio (LF-100120)' => [''],
            'flag desligado' => ['false'],
        ];
    }

    /** Sem sessão, o grupo continua a mandar para o login e não para o 403. */
    public function test_visitante_sem_sessao_vai_para_o_login(): void
    {
        $this->get(route('dashboard.production'))->assertRedirect(route('login'));
    }
}
