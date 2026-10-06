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
 *
 * ---------------------------------------------------------------------------
 * ORDEM DE MERGE E EDIÇÕES À MÃO — ler ANTES de fazer merge deste ramo
 * ---------------------------------------------------------------------------
 *
 * Ordem verificada com `git merge-tree`, a única que não parte nada:
 *
 *     #293 → #338 → #341 → #343 → #290 + #344
 *
 * O #290 × #343 só dá conflito em HandleInertiaRequests.php: o routes/web.php
 * faz auto-merge LIMPO, e é essa a colisão silenciosa que este ficheiro existe
 * para apanhar. O #341 tem de entrar antes ou ao mesmo tempo que o #290 —
 * senão o botão «Produção» da Administrativa (que em `main` ainda aponta a
 * dashboard.team) manda-a para casa, sem conflito e com a suite toda verde.
 *
 * Edições à mão que o merge exige, por ficheiro:
 *
 *  1. ESTE ficheiro — esvaziar PENDING_ROUTES assim que o #343 entrar:
 *
 *         private const PENDING_ROUTES = [];
 *
 *     É a ÚNICA edição que falta aqui: o 404 da flag EXPERIMENTAL_FEATURES já
 *     está tratado nos dois testes que o apanhavam (ver abaixo). Depois dela
 *     este ficheiro fica verde: 12 passed no estado fundido com o #343.
 *
 *     Esta lista de três edições foi CORRIDA de ponta a ponta no estado
 *     fundido, não apenas escrita — veredicto da revisão adversarial em
 *     https://github.com/lfimovida/lf-seguros-web/pull/344#issuecomment-5768307422
 *
 *  2. app/Http/Middleware/HandleInertiaRequests.php — ao resolver contra
 *     `main`: APAGAR o bloco 'creditLeadsVisible' (o `main` retirou-o em
 *     545305af7, [[LF-1137]]; o ramo do #290 é anterior e ainda o traz) e
 *     MANTER o 'deniedDashboardPanels' com o filtro Route::has().
 *
 *  3. tests/js/chargesTabCreditOnly.test.mjs — as duas edições que o revisor
 *     do #343 já nomeou, na MESMA alteração: tirar 'AdministrativeCoordinator.jsx'
 *     da lista do chão E baixar `assert.ok(checked >= 6)` para `>= 5`.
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
        // LF-1380 — o Diretor de Operações entra nos separadores do dashboard dele.
        'dashboard.analyse' => ['CEO', 'SuperAdmin', 'AdministrativeCoordinator', 'OperationsDirector'],
        'dashboard.contracts' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],
        'dashboard.team' => ['CEO', 'TeamDirector', 'JuniorDistrictDirector'],
        'dashboard.ddjs' => ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.des' => ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.cs' => ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.payments' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.close' => ['CEO', 'FinancialDirector'],
        'dashboard.expenses' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.total' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.credit' => ['CEO', 'SuperAdmin', 'CreditManager', 'OperationsDirector'],
        'dashboard.wallets' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.production' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator', 'OperationsDirector'],
    ];

    /**
     * Rotas já classificadas no mapa mas que ainda não existem NESTE ramo,
     * porque chegam por outro PR em voo. Classificá-las antes é inerte e evita
     * o pior caso: o PR da rota faz merge limpo (ficheiros diferentes) e a
     * rota nasce a devolver 403 a toda a gente.
     *
     *  - dashboard.close — /painel/fecho, [[LF-1376]] / PR #343.
     *
     * Quando a rota chegar, tira-se daqui: o teste de cobertura fica vermelho
     * enquanto ela existir e continuar nesta lista, portanto não se esquece.
     * É o ponto 1 da lista de edições à mão no docblock da classe.
     */
    private const PENDING_ROUTES = [
        'dashboard.close',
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
        $underPainel = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => $route->uri() === 'painel' || str_starts_with($route->uri(), 'painel/'));

        // O grupo é o que leva este gate. Desde o merge com main há rotas com
        // URI /painel/… FORA do grupo (painel/consulta-contratos, com o seu
        // próprio `role:CEO|AdministrativeCoordinator`) — não são deste mapa,
        // mas nenhuma rota debaixo de /painel pode ficar sem gate de papel.
        foreach ($underPainel as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertTrue(
                in_array('dashboard.access', $middleware, true)
                    || collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'role:')),
                "A rota {$route->getName()} ({$route->uri()}) está debaixo de /painel sem gate de papel."
            );
        }

        $group = $underPainel
            ->filter(fn ($route) => in_array('dashboard.access', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->getName())
            ->values()
            ->sort()
            ->all();

        // Âncora: o filtro por middleware tem de encontrar o grupo — sem isto,
        // um grupo que perdesse o gate dava uma lista vazia e a comparação
        // abaixo falhava por outra razão, ou uma matriz vazia passava.
        $this->assertContains('dashboard.production', $group);

        $this->assertSame(
            collect(array_keys(self::MATRIX))
                ->reject(fn ($name) => in_array($name, self::PENDING_ROUTES, true))
                ->sort()->values()->all(),
            collect($group)->values()->all(),
            'Há rotas em /painel/* que esta matriz não cobre (ou vice-versa). '
            .'Se a rota acabou de chegar de outro PR, tire-a de PENDING_ROUTES.'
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

            // Rota classificada à frente do PR que a cria (PENDING_ROUTES):
            // começa a ser testada sozinha assim que ela existir.
            if (! Route::has($name)) {
                continue;
            }

            foreach (self::ROLES as $role) {
                if (in_array($role, $allowed, true)) {
                    continue;
                }

                $response = $this->actingAs($this->users[$role])->get(route($name));

                // O Coordenador Nacional numa página que o #412 lhe tirou
                // recebe a resposta do `national-coordinator.blocked`: a
                // página inicial.
                if ($role === 'NationalCoordinator'
                    && in_array('national-coordinator.blocked', Route::getRoutes()->getByName($name)->gatherMiddleware(), true)) {
                    $response->assertRedirect(route('homepage'));

                    continue;
                }

                // Quem está em REDIRECT_HOME é recusado à mesma, mas vai para
                // casa em vez de ver «Acesso Negado»: a área não é dele por
                // decisão do cliente, não por fronteira de autorização. Nos
                // separadores de estrutura isso vale para todos os papéis de
                // fora (REDIRECT_HOME_EVERYONE_ELSE, contrato de main).
                if (in_array($role, DashboardAccess::REDIRECT_HOME[$name] ?? [], true)
                    || in_array($name, DashboardAccess::REDIRECT_HOME_EVERYONE_ELSE, true)) {
                    $response->assertRedirect(route('dashboard'));

                    continue;
                }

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

            // Rota classificada à frente do PR que a cria (PENDING_ROUTES):
            // começa a ser testada sozinha assim que ela existir.
            if (! Route::has($name)) {
                continue;
            }

            // /painel/fecho passa a existir com o #343, mas o close() abre com
            // abort_unless(Features::experimental(), 404) e em testes a
            // EXPERIMENTAL_FEATURES não está definida: a rota devolve 404 à
            // PRÓPRIA audiência. O Route::has() acima resolve a EXISTÊNCIA da
            // rota, não o que a flag deixa passar.
            //
            // Ligar a flag para esta varredura NÃO serve: com ela ligada o
            // FINANCIAL_RETIRED_TABS do #343 manda a Financeira para casa em
            // contracts/total/expenses/payments e trocava-se este vermelho por
            // 302 noutras quatro rotas. O gate de papel de /painel/fecho é
            // medido no teste dedicado lá em baixo, esse sim com a flag ligada.
            if ($name === 'dashboard.close' && ! \App\Support\Features::experimental()) {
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
    public function test_a_recusa_nao_depende_do_flag_dashboards_available(string $flag, bool $aberto): void
    {
        putenv("DASHBOARDS_AVAILABLE={$flag}");
        $_ENV['DASHBOARDS_AVAILABLE'] = $flag;
        $_SERVER['DASHBOARDS_AVAILABLE'] = $flag;

        try {
            // A rota lê config('lf.dashboards_available'), carregada no arranque,
            // antes deste putenv: relê config/lf.php com a variável já trocada,
            // senão os três casos corriam todos com o valor por omissão (PR #303).
            config(['lf.dashboards_available' => (require config_path('lf.php'))['dashboards_available']]);
            $this->assertSame($aberto, config('lf.dashboards_available'), "DASHBOARDS_AVAILABLE='{$flag}' não chegou à rota.");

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
            'flag ligado' => ['true', true],
            'flag vazio (LF-100120)' => ['', false],
            'flag desligado' => ['false', false],
        ];
    }

    /** Sem sessão, o grupo continua a mandar para o login e não para o 403. */
    public function test_visitante_sem_sessao_vai_para_o_login(): void
    {
        $this->get(route('dashboard.production'))->assertRedirect(route('login'));
    }

    /**
     * A colisão silenciosa entre este PR e o [[LF-1375]] (PR #341).
     *
     * O #341 aplica as decisões da reunião de 20/09/2026 para a Coordenadora
     * Administrativa: fora o separador de equipa (que ela via vazio, por não
     * ter subordinados), dentro a Produção da empresa inteira; e fora as áreas
     * de cobranças e pagamentos, que ficam no CEO e na Financeira.
     *
     * O git não assinala o choque porque os dois lados não tocam nas mesmas
     * linhas: o #341 EDITA a constante TEAM_TAB_ROLES do controlador e este PR
     * APAGA-A, passando o guardTeamTab() a ler o mapa daqui. Num merge, a
     * edição do #341 desaparece sem conflito e a decisão do cliente é desfeita
     * em silêncio. Este teste fixa as duas pontas — o mapa E o que o
     * controlador lê dele — para que a reversão volte a ser barulhenta.
     */
    public function test_o_mapa_respeita_as_decisoes_do_dashboard_da_administrativa(): void
    {
        $admin = $this->users['AdministrativeCoordinator'];

        // Decisão 3 — a Produção da empresa abre-lhe.
        $this->assertContains('AdministrativeCoordinator', DashboardAccess::ROUTE_ROLES['dashboard.production']);
        $this->actingAs($admin)->get(route('dashboard.production'))->assertOk();

        // Decisão 3, o outro lado — o separador de equipa não é dela, e o que
        // ela VÊ é a ida para casa, não «Acesso Negado» (ver REDIRECT_HOME).
        $this->assertNotContains('AdministrativeCoordinator', DashboardAccess::ROUTE_ROLES['dashboard.team']);
        $this->actingAs($admin)->get(route('dashboard.team'))->assertRedirect(route('dashboard'));

        // Defesa em profundidade: mesmo sem o middleware, o guardTeamTab() do
        // controlador — que desde este PR lê ESTE mapa — tem de a mandar para
        // casa em vez de lhe desenhar o separador vazio. É esta leitura que
        // tornava a reversão invisível.
        $teamTabRoles = new \ReflectionMethod(\App\Http\Controllers\DashboardController::class, 'teamTabRoles');
        $teamTabRoles->setAccessible(true);
        $this->assertNotContains('AdministrativeCoordinator', $teamTabRoles->invoke(null, 'team'));

        // Decisões 5 e 6 — pagamentos saem-lhe, e também por redirect, para
        // ser a MESMA resposta que o PAYMENTS_HIDDEN_ROLES do #341 lhe dá.
        $this->assertNotContains('AdministrativeCoordinator', DashboardAccess::ROUTE_ROLES['dashboard.payments']);
        $this->actingAs($admin)->get(route('dashboard.payments'))->assertRedirect(route('dashboard'));

        // ... mas continuam a abrir ao CEO e à Financeira, nas duas rotas.
        foreach (['CEO', 'FinancialDirector'] as $role) {
            foreach (['dashboard.payments', 'dashboard.charges'] as $name) {
                $this->assertSame(
                    200,
                    $this->actingAs($this->users[$role])->get(route($name))->getStatusCode(),
                    "{$role} devia continuar a ver {$name}."
                );
            }
        }
    }

    /**
     * A recusa amigável é para a área que não é do papel — NÃO é uma segunda
     * porta. Quem está fora por fronteira de autorização continua a levar 403,
     * e o payload nunca é construído em nenhum dos dois casos.
     */
    public function test_a_ida_para_casa_nao_e_uma_segunda_porta(): void
    {
        foreach (DashboardAccess::REDIRECT_HOME as $name => $roles) {
            // Nenhum papel de REDIRECT_HOME pode estar também na audiência.
            $this->assertSame(
                [],
                array_intersect($roles, DashboardAccess::ROUTE_ROLES[$name] ?? []),
                "{$name}: um papel não pode ser audiência e ser mandado para casa."
            );

            // E quem não é nem uma coisa nem outra continua a levar 403 —
            // excepto nos separadores de estrutura, onde toda a gente de fora
            // vai para casa (REDIRECT_HOME_EVERYONE_ELSE).
            if (in_array($name, DashboardAccess::REDIRECT_HOME_EVERYONE_ELSE, true)) {
                continue;
            }

            $this->actingAs($this->users['Consultant'])
                ->get(route($name))
                ->assertStatus(403);
        }

        // Âncora: o ciclo acima tem de ter medido pelo menos um 403 (o de
        // /painel/pagamentos), senão passava por vacuidade.
        $this->assertArrayHasKey('dashboard.payments', DashboardAccess::REDIRECT_HOME);
        $this->assertNotContains('dashboard.payments', DashboardAccess::REDIRECT_HOME_EVERYONE_ELSE);
    }

    /**
     * Merge com main: os separadores de estrutura e o bloqueio do CN recusam
     * com redirect — mas recusam. O payload não chega ao browser.
     */
    public function test_os_redirects_do_merge_continuam_a_recusar(): void
    {
        // Positiva primeiro: quem tem o separador vê-o.
        $this->actingAs($this->users['TeamDirector'])->get(route('dashboard.team'))->assertOk();

        foreach (DashboardAccess::REDIRECT_HOME_EVERYONE_ELSE as $name) {
            $this->actingAs($this->users['Consultant'])
                ->get(route($name))
                ->assertRedirect(route('dashboard'));
        }

        // O CN em /painel/analisar e /painel/contratos: página inicial (#412).
        $this->actingAs($this->users['CEO'])->get(route('dashboard.analyse'))->assertOk();
        foreach (['dashboard.analyse', 'dashboard.contracts'] as $name) {
            $this->actingAs($this->users['NationalCoordinator'])
                ->get(route($name))
                ->assertRedirect(route('homepage'));
        }
    }

    /**
     * A segunda colisão silenciosa da mesma noite, e da mesma família.
     *
     * O [[LF-1376]] (PR #343) acrescenta `/painel/fecho` ao grupo `painel` com
     * o seu próprio `->middleware(['role:CEO|FinancialDirector'])`. Os dois PRs
     * mexem em ficheiros diferentes e fazem merge limpo — mas este middleware é
     * o PRIMEIRO do grupo e recusa por omissão, portanto o `role:` da rota
     * nunca chega a correr e a rota nasce a dar 403 à própria Financeira, que
     * o index() manda para lá. A entrada no mapa é inerte até a rota existir.
     */
    public function test_o_mapa_ja_classifica_a_rota_de_fecho_da_financeira(): void
    {
        $this->assertArrayHasKey('dashboard.close', DashboardAccess::ROUTE_ROLES);
        $this->assertSame(
            ['CEO', 'FinancialDirector'],
            DashboardAccess::ROUTE_ROLES['dashboard.close'],
            'A audiência de /painel/fecho tem de ser a mesma do `role:` que o PR #343 escreve na rota.'
        );
    }

    /**
     * E quando a rota chegar, o comportamento fica preso: a Financeira entra,
     * o Consultor não. Enquanto o #343 não fizer merge não há rota para pedir,
     * por isso este teste anuncia-se como saltado em vez de passar em falso.
     *
     * Quando ela chegar, é o gate de PAPEL que se mede — por isso a flag
     * experimental é ligada aqui dentro, senão media-se o 404 do close().
     */
    public function test_a_rota_de_fecho_deixa_entrar_a_financeira_e_recusa_o_consultor(): void
    {
        if (! Route::has('dashboard.close')) {
            $this->markTestSkipped('/painel/fecho ainda não existe neste ramo (chega no PR #343 / LF-1376).');
        }

        // A flag é ligada AQUI e só aqui. O close() do #343 abre com
        // abort_unless(Features::experimental(), 404) e a EXPERIMENTAL_FEATURES
        // não está definida em testes; sem isto este teste mediria o 404 da
        // flag em vez do gate de papel que quer prender.
        config(['features.experimental' => true]);

        foreach (['CEO', 'FinancialDirector'] as $role) {
            $this->assertSame(
                200,
                $this->actingAs($this->users[$role])->get(route('dashboard.close'))->getStatusCode(),
                "{$role} devia abrir /painel/fecho."
            );
        }

        $this->actingAs($this->users['Consultant'])
            ->get(route('dashboard.close'))
            ->assertStatus(403);
    }
}
