<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use App\Support\ReviewProposalsAccess;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100272 — um cartão da página inicial nunca aponta para uma rota que
 * recusa quem o vê.
 *
 * «Rever Propostas» era desenhado sem condição na «Área Administrativa» — que é
 * também a página inicial do Diretor de Operações e (via a página do CEO) do
 * SuperAdmin — e ProposalsController::reviewProposals devolvia-lhes 404. A
 * divergência foi descoberta por alguém a clicar; este teste torna-a uma falha.
 *
 * Como funciona: a página inicial recebe `routeAccess` (HandleInertiaRequests),
 * um mapa cartão → pode entrar. O cartão só é desenhado quando o valor é true
 * (provado em tests/js/homepageReviewProposalsCard.test.mjs). Aqui percorrem-se
 * TODOS os papéis do RolesSeeder × TODAS as entradas de `routeAccess` (lidas da
 * resposta, não de uma lista neste ficheiro) e faz-se o GET da rota do cartão
 * com esse papel:
 *   • true  → a rota tem de abrir (2xx) — nem 403/404, nem 500;
 *   • false → a rota tem de recusar (404, 403, ou redireccionar para a página
 *             inicial / o painel — ver refused()) — senão o cartão está a
 *             esconder-se de quem podia entrar, e as duas pontas divergiram.
 * Um cartão novo com guarda entra no percurso ao ganhar a sua entrada em
 * `routeAccess` e em ROUTE_FOR.
 */
class HomepageCardRouteCoherenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Papéis do RolesSeeder que não têm página inicial: a sessão termina ao
     * abri-la (LF-100326 — o mesmo que o login faz). Lista fechada e ordenada —
     * ver o fim do percurso. Até ao LF-100326 havia aqui quatro papéis sem
     * página (davam 500); três ganharam página e passaram a ser percorridos.
     */
    private const ROLES_LOGGED_OUT = [
        'Inactive',
    ];

    /**
     * Entrada de `routeAccess` → a rota que o cartão abre. Mesma ordem que em
     * HandleInertiaRequests (o percurso compara as chaves).
     */
    private const ROUTE_FOR = [
        'reviewProposals' => 'proposal.review',
        // Open to all but the Coordenador Nacional (NationalCoordinatorBlockedRoutes).
        'ranking' => 'ranking.index',
        'documents' => 'documents',
        'calendar' => 'calendar',
        'dashboardLeads' => 'dashboard.leads',
        // LF-100326 — os três cartões do Imobiliário (Casas, Configurações,
        // Estatísticas: as três rotas têm o mesmo middleware).
        'housingManagement' => 'admin.houses.index',
        // LF-100338
        'processes' => 'processes',
        // LF-100195 — o cartão «Organograma» (OrganogramaAccess).
        'organograma' => 'organograma.index',
        // LF-1166 — Processos de Imobiliário.
        'realEstateProcesses' => 'real-estate.processes',
        'commissionsFinancial' => 'commissions.financial',
        'dashboardTeam' => 'dashboard.team',
        'pdeadsEligible' => 'pdeads.eligible',
        'financialEscriturados' => 'financial.escriturados',
        'generateCommissions' => 'commissions.generate',
        'rvsSync' => 'rvs.sync',
        // LF-100197
        'paymentsInternal' => 'payments.internal',
        'paymentsConsultant' => 'payments.consultant',
        // LF-1653 — «Consulta de Contratos» (CEO, Coordenadora Administrativa, Financeira).
        'consultantContracts' => 'consultant-contracts.index',
        // LF-1656 — «Contabilidade» (flag + CEO/DF).
        'accounting' => 'accounting.index',
        // LF-100372 — o envelope do topo (caixa inteligente do email dos processos).
        'processEmail' => 'process-email.inbox',
        // LF-1558 — Marketing → Estúdio (flag + Configurações Gerais).
        'marketingStudio' => 'marketing-studio.index',
        // LF-100512 — «Reuniões da Mida» no menu (só CEO por omissão).
        'midaMeetings' => 'mida-meetings.index',
        // LF-100361 — o painel financeiro das reuniões (CEO + SuperAdmin).
        'midaMeetingFinance' => 'mida-meetings.finance',
        // LF-1161 — «O Meu Contrato» (o formando; o convertido em leitura).
        'myContract' => 'academy.trainee.contract',
    ];

    /**
     * Como cada rota recusa quem não pode entrar: um estado (404 / 403), ou a
     * redirecção para onde manda (a página inicial — `role:` e
     * HousingManagementAccess, com mensagem de erro — ou o painel, no separador
     * Equipa). Qualquer outra resposta a um cartão escondido é divergência.
     */
    private const REFUSED_AS = [
        'reviewProposals' => 404,
        'ranking' => 'homepage',
        'documents' => 'homepage',
        'calendar' => 'homepage',
        'dashboardLeads' => 'homepage',
        'housingManagement' => 'homepage',
        'processes' => 404,
        'organograma' => 404,
        'realEstateProcesses' => 403,
        'commissionsFinancial' => 403,
        'dashboardTeam' => 'dashboard',
        'pdeadsEligible' => 'homepage',
        'financialEscriturados' => 'homepage',
        'generateCommissions' => 'homepage',
        'rvsSync' => 'homepage',
        // LF-100197 — `role:` manda para a página inicial.
        'paymentsInternal' => 'homepage',
        'paymentsConsultant' => 'homepage',
        'consultantContracts' => 'homepage',
        'processEmail' => 404,
        'marketingStudio' => 404,
        'midaMeetings' => 403,
        'midaMeetingFinance' => 403,
        // LF-1161 — o mesmo redirect que o `role:Trainee` dava.
        'myContract' => 'homepage',
        // LF-1656 — 404, para a área não se anunciar.
        'accounting' => 404,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        // LF-100372 — o email dos processos vem desligado por omissão; aqui
        // liga-se, para o envelope ser percorrido como os outros cartões.
        config(['process_email.enabled' => true]);
        // LF-1558 — o Estúdio de Marketing também vem desligado por omissão.
        config(['services.marketing_studio.enabled' => true]);
        // LF-1656 — a «Contabilidade» vem desligada por omissão; ligada aqui para
        // o cartão ser percorrido (o CEO tem de o receber e a rota abrir).
        config(['features.accounting' => true]);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function userWithRole(string $role, bool $insurance = true): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'can_access_insurance' => $insurance,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /** O `routeAccess` que a página inicial entrega a este utilizador. */
    private function routeAccessOnHomepage(User $user): array
    {
        $access = null;
        $this->actingAs($user)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$access, $user) {
                // LF-100326 — um papel sem Homepage/<Papel>.jsx cai na página
                // por omissão (sem cartões): percorrê-lo não provaria nada, e
                // o papel ficou sem página — pára aqui.
                $this->assertNotSame('Homepage/'.\App\Http\Controllers\HomepageController::FALLBACK_PAGE,
                    $page->toArray()['component'],
                    'o papel '.$user->getRoleNames()->implode('+').' não tem página inicial própria');
                $access = $page->toArray()['props']['routeAccess'] ?? null;
            });
        $this->assertIsArray($access, 'a página inicial não trouxe routeAccess');

        return $access;
    }

    private function visit(User $user, string $routeName): TestResponse
    {
        return $this->actingAs($user)->get(route($routeName));
    }

    /** A rota do cartão recusou, da forma que essa rota recusa. */
    private function refused(TestResponse $response, string $card): bool
    {
        $how = self::REFUSED_AS[$card];

        return is_int($how)
            ? $response->status() === $how
            : $response->isRedirect(route($how));
    }

    private function describe(TestResponse $response): string
    {
        return $response->isRedirect()
            ? $response->status().' → '.parse_url((string) $response->headers->get('Location'), PHP_URL_PATH)
            : (string) $response->status();
    }

    public function test_every_role_card_offered_on_the_homepage_is_one_the_route_accepts(): void
    {
        $roles = \Spatie\Permission\Models\Role::pluck('name')->all();
        $this->assertContains('OperationsDirector', $roles);

        $offered = 0;
        $withheld = 0;
        $divergences = [];

        $loggedOut = [];

        foreach ($roles as $role) {
            $user = $this->userWithRole($role);

            // Um papel sem página inicial não tem cartões para oferecer: a
            // sessão termina ao abri-la (LF-100326).
            if (in_array($role, self::ROLES_LOGGED_OUT, true)) {
                $this->actingAs($user)->get(route('homepage'))->assertRedirect(route('login'));
                $loggedOut[] = $role;
                continue;
            }

            $access = $this->routeAccessOnHomepage($user);

            $this->assertSame(array_keys(self::ROUTE_FOR), array_keys($access),
                'routeAccess ganhou/perdeu uma entrada: acrescente-a a ROUTE_FOR para o percurso a cobrir');

            foreach ($access as $card => $drawn) {
                $response = $this->visit($user, self::ROUTE_FOR[$card]);
                $status = $response->status();
                if ($drawn) {
                    $offered++;
                    // Tem de ABRIR: 2xx. Um 500 também é um cartão que mente
                    // (foi o caso do Formando, com $effectiveUserIds por definir).
                    if ($status < 200 || $status >= 300) {
                        $divergences[] = "{$role}: cartão {$card} desenhado, rota devolve {$this->describe($response)}";
                    }
                } else {
                    $withheld++;
                    // LF-1437 — o 3D Designer é recusado com 403 em qualquer rota
                    // fora da sua lista (RestrictVisualDesigner), antes da guarda
                    // própria da rota.
                    $refusedEarly = $role === \App\Support\VisualDesignerAccess::ROLE && $status === 403;
                    if (! $refusedEarly && ! $this->refused($response, $card)) {
                        $divergences[] = "{$role}: cartão {$card} escondido, mas a rota não recusa como devia ({$this->describe($response)})";
                    }
                }
            }
        }

        // Os saltados são EXATAMENTE estes: o salto nunca é silencioso.
        sort($loggedOut);
        $this->assertSame(self::ROLES_LOGGED_OUT, $loggedOut);

        $this->assertSame([], $divergences);

        // Âncoras: o percurso viu os dois lados, senão prova nada.
        $this->assertGreaterThan(0, $offered, 'nenhum papel recebeu cartão nenhum');
        $this->assertGreaterThan(0, $withheld, 'nenhum papel ficou sem cartão');
    }

    /** @return array<string, array{string}> */
    public static function rolesTheRouteRefuses(): array
    {
        return [
            'Diretor de Operações' => ['OperationsDirector'],
            'SuperAdmin (página inicial do CEO)' => ['SuperAdmin'],
        ];
    }

    /** @dataProvider rolesTheRouteRefuses */
    public function test_role_the_route_refuses_gets_no_card_and_still_404(string $role): void
    {
        $ceo = $this->userWithRole('CEO');
        $this->assertTrue($this->routeAccessOnHomepage($ceo)['reviewProposals']);

        $user = $this->userWithRole($role);

        $this->assertFalse($this->routeAccessOnHomepage($user)['reviewProposals']);
        $this->visit($user, 'proposal.review')->assertNotFound();
    }

    /** @return array<string, array{string}> */
    public static function rolesThatReview(): array
    {
        return [
            'CEO' => ['CEO'],
            // LF-1503 (André 22/10) — o Coordenador Nacional voltou: a rede
            // toda, com o cartão na sua página inicial (não tem «Área
            // Administrativa»).
            'Coordenador Nacional' => ['NationalCoordinator'],
            'Coordenador' => ['Coordinator'],
            'Consultor' => ['Consultant'],
            'Formando' => ['Trainee'],
        ];
    }

    /** @dataProvider rolesThatReview */
    public function test_role_that_reviews_sees_the_card_and_gets_in(string $role): void
    {
        $user = $this->userWithRole($role);

        $this->assertTrue($this->routeAccessOnHomepage($user)['reviewProposals']);
        $this->visit($user, 'proposal.review')->assertOk();
    }

    public function test_credit_only_user_gets_no_card_even_with_a_reviewing_role(): void
    {
        $ceo = $this->userWithRole('CEO');
        $this->assertTrue($this->routeAccessOnHomepage($ceo)['reviewProposals']);

        $creditOnly = $this->userWithRole('Consultant', insurance: false);

        $this->assertFalse($this->routeAccessOnHomepage($creditOnly)['reviewProposals']);
        $this->visit($creditOnly, 'proposal.review')->assertNotFound();
    }

    public function test_access_rule_roles_are_exactly_the_roles_the_route_serves(): void
    {
        // Não é uma segunda lista: cada papel de ROLES tem de abrir a página de
        // facto — incluindo o Formando, a quem o ramo Trainee dava 500.
        foreach (ReviewProposalsAccess::ROLES as $role) {
            $status = $this->visit($this->userWithRole($role), 'proposal.review')->status();
            $this->assertSame(200, $status, "{$role} está em ROLES mas a rota não abre ({$status})");
        }
        $this->assertContains('CEO', ReviewProposalsAccess::ROLES);
    }

    /** @return array<string, array{string, string}> */
    public static function twoRolePairs(): array
    {
        return [
            // Um papel que a rota serve + um que não serve, nos dois sentidos
            // de id (OperationsDirector tem id menor que CEO; NationalCoordinator
            // tem id menor que OperationsDirector no RolesSeeder).
            'Diretor de Operações + CEO' => ['OperationsDirector', 'CEO'],
            'Diretor de Operações + Coordenador Nacional' => ['OperationsDirector', 'NationalCoordinator'],
            // Dois papéis que a rota serve, com ramos de dados diferentes (LF-1503).
            'Diretor de Equipa + Coordenador Nacional' => ['TeamDirector', 'NationalCoordinator'],
        ];
    }

    /**
     * A regra lê o primeiro papel (é o que o controlador usa para o ramo de
     * dados). O risco medido na revisão: a resposta mudar com a ORDEM em que os
     * papéis foram atribuídos. Não muda — o «primeiro» é o de menor id —, e o
     * cartão e a rota têm de concordar nas duas ordens.
     *
     * @dataProvider twoRolePairs
     */
    public function test_two_roles_card_and_route_agree_in_either_assignment_order(string $a, string $b): void
    {
        $seen = [];
        foreach ([[$a, $b], [$b, $a]] as $order) {
            $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
            foreach ($order as $role) {
                $user->assignRole($role);
            }
            $user = User::find($user->id);

            $drawn = $this->routeAccessOnHomepage($user)['reviewProposals'];
            $status = $this->visit($user, 'proposal.review')->status();
            $this->assertSame($drawn ? 200 : 404, $status,
                implode('+', $order).': cartão '.($drawn ? 'desenhado' : 'escondido')." e rota {$status}");
            $seen[implode('+', $order)] = $drawn;
        }

        $this->assertCount(1, array_unique($seen), 'a ordem de atribuição dos papéis mudou o cartão: '.json_encode($seen));
    }

    /**
     * LF-100272 — a inicialização `$effectiveUserIds = null` antes do `if`
     * não pode abrir a rede ao Formando: o ramo Trainee salta a query toda e
     * só junta dados de demonstração. Âncora: o CEO vê a proposta real.
     */
    public function test_trainee_gets_in_but_sees_no_real_proposal(): void
    {
        $owner = $this->userWithRole('Consultant');
        $real = \App\Models\Proposal::factory()->insurance()->create(['creator_id' => $owner->id]);

        $idsFor = function (User $viewer, array $query = []): array {
            $ids = null;
            $this->actingAs($viewer)->get(route('proposal.review', $query))
                ->assertOk()
                ->assertInertia(function (Assert $page) use (&$ids) {
                    $ids = collect($page->toArray()['props']['proposals'])
                        ->reject(fn ($p) => $p['is_mock'] ?? false)
                        ->pluck('id')->all();
                });

            return $ids;
        };

        $this->assertContains($real->id, $idsFor($this->userWithRole('CEO')));

        $trainee = $this->userWithRole('Trainee');
        $this->assertSame([], $idsFor($trainee));
        // Nem pedindo explicitamente os ids de outra pessoa.
        $this->assertSame([], $idsFor($trainee, ['user_ids' => (string) $owner->id]));
    }

    // ─── LF-100338 — os cartões que mentiam além do «Rever Propostas» ───────

    /** Os quatro cartões que o Coordenador e o CN viam e a rota recusava. */
    private const COORDINATOR_REFUSED = ['housingManagement', 'pdeadsEligible'];

    /** As três rotas do Imobiliário, todas atrás de HousingManagementAccess. */
    private const HOUSING_ROUTES = ['admin.houses.index', 'admin.real-estate.settings', 'admin.real-estate.analytics'];

    /** As rotas de um cartão (o do Imobiliário são três). */
    private function routesOf(string $card): array
    {
        return $card === 'housingManagement' ? self::HOUSING_ROUTES : [self::ROUTE_FOR[$card]];
    }

    /** Os sete cartões que o SuperAdmin via (página do CEO) e a rota recusava. */
    private const SUPERADMIN_REFUSED = [
        'processes' => 404,
        'commissionsFinancial' => 403,
        'dashboardTeam' => 'dashboard',
        'pdeadsEligible' => 'homepage',
        'financialEscriturados' => 'homepage',
        'generateCommissions' => 'homepage',
        'rvsSync' => 'homepage',
    ];

    /**
     * Cartões pessoais: dependem do percurso da PESSOA, não do papel. LF-1161 —
     * «O Meu Contrato» é do formando ou de quem foi convertido; um CEO nunca o
     * tem (e a rota recusa-o, o que o percurso por papéis já confirma).
     */
    private const PERSONAL_CARDS = ['myContract'];

    public function test_ceo_keeps_every_card_and_every_route_opens(): void
    {
        $ceo = $this->userWithRole('CEO');
        $access = $this->routeAccessOnHomepage($ceo);

        $this->assertSame(array_keys(self::ROUTE_FOR), array_keys($access));
        foreach (self::ROUTE_FOR as $card => $routeName) {
            if (in_array($card, self::PERSONAL_CARDS, true)) {
                $this->assertFalse($access[$card], "CEO recebeu o cartão pessoal {$card}");
                continue;
            }
            $this->assertTrue($access[$card], "CEO perdeu o cartão {$card}");
            $status = $this->visit($ceo, $routeName)->status();
            $this->assertTrue($status >= 200 && $status < 300, "CEO: {$routeName} devolve {$status}");
        }
    }

    /** @return array<string, array{string}> */
    public static function coordinatorRoles(): array
    {
        return [
            'Coordenador' => ['Coordinator'],
            'Coordenador Nacional' => ['NationalCoordinator'],
        ];
    }

    /** @dataProvider coordinatorRoles */
    public function test_coordinator_gets_no_real_estate_or_pdeads_card_and_the_routes_still_redirect(string $role): void
    {
        // Âncora: o CEO recebe os quatro cartões e as rotas abrem-lhe.
        $ceo = $this->userWithRole('CEO');
        $ceoAccess = $this->routeAccessOnHomepage($ceo);
        foreach (self::COORDINATOR_REFUSED as $card) {
            $this->assertTrue($ceoAccess[$card]);
            foreach ($this->routesOf($card) as $routeName) {
                $this->visit($ceo, $routeName)->assertOk();
            }
        }

        $user = $this->userWithRole($role);
        $access = $this->routeAccessOnHomepage($user);
        // O papel continua a receber cartões (não é um routeAccess todo a false).
        // LF-1503 — os dois coordenadores revêem propostas.
        $this->assertTrue($access['reviewProposals']);
        $this->assertTrue($access['processes']);

        foreach (self::COORDINATOR_REFUSED as $card) {
            $this->assertFalse($access[$card], "{$role} ainda recebe o cartão {$card}");
            // A rota não mudou: continua a mandar para a página inicial.
            foreach ($this->routesOf($card) as $routeName) {
                $this->visit($user, $routeName)->assertRedirect(route('homepage'));
            }
        }
    }

    public function test_superadmin_gets_none_of_the_seven_refused_cards_and_the_routes_still_refuse(): void
    {
        $ceo = $this->userWithRole('CEO');
        $ceoAccess = $this->routeAccessOnHomepage($ceo);
        foreach (array_keys(self::SUPERADMIN_REFUSED) as $card) {
            $this->assertTrue($ceoAccess[$card]);
        }

        $superAdmin = $this->userWithRole('SuperAdmin');
        $access = $this->routeAccessOnHomepage($superAdmin);

        // Âncora: o imobiliário deixa o SuperAdmin entrar, e o cartão fica.
        $this->assertTrue($access['housingManagement']);
        $this->visit($superAdmin, 'admin.houses.index')->assertOk();

        foreach (self::SUPERADMIN_REFUSED as $card => $refusal) {
            $this->assertFalse($access[$card], "SuperAdmin ainda recebe o cartão {$card}");
            $response = $this->visit($superAdmin, self::ROUTE_FOR[$card]);
            if (is_int($refusal)) {
                $response->assertStatus($refusal);
            } else {
                $response->assertRedirect(route($refusal));
            }
        }
    }

    public function test_route_role_gate_reads_the_role_list_from_the_route_itself(): void
    {
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');

        $this->assertTrue(\App\Support\RouteRoleGate::allows($ceo, 'rvs.sync'));
        $this->assertFalse(\App\Support\RouteRoleGate::allows($consultant, 'rvs.sync'));

        // Uma rota cuja guarda não é `role:` não pode passar por «deixa entrar».
        $this->expectException(\LogicException::class);
        \App\Support\RouteRoleGate::allows($ceo, 'processes');
    }

    /**
     * Revisão do #405 — `role:A,B` (vírgulas) é a outra grafia em routes/*.php:
     * o Laravel parte no `,` e o RoleMiddleware recebe cada papel à parte. Lida
     * só no `|`, a lista virava um papel «A,B» que ninguém tem, e o cartão
     * esconder-se-ia a TODOS, CEO incluído.
     */
    public function test_route_role_gate_reads_comma_separated_role_lists(): void
    {
        $this->assertSame(
            [['CreditManager', 'CEO', 'JuniorDistrictDirector']],
            \App\Support\RouteRoleGate::roleLists('process.update-credit-manager'),
        );

        // Âncora: o CEO, a meio da lista, passa — com a lista partida só no `|` não passava.
        $this->assertTrue(\App\Support\RouteRoleGate::allows($this->userWithRole('CEO'), 'process.update-credit-manager'));
        $this->assertTrue(\App\Support\RouteRoleGate::allows($this->userWithRole('JuniorDistrictDirector'), 'process.update-credit-manager'));
        $this->assertFalse(\App\Support\RouteRoleGate::allows($this->userWithRole('Consultant'), 'process.update-credit-manager'));
    }

    /**
     * Revisão do #405 — o gate corre no share() de TODAS as páginas Inertia.
     * Fora dos testes/local, uma rota sem `role:` (ou renomeada) não pode dar
     * 500 a toda a gente: reporta e esconde o cartão. Nos testes lança (o teste
     * acima), e o percurso de cima fica vermelho.
     */
    public function test_route_role_gate_fails_closed_and_reports_outside_tests(): void
    {
        $ceo = $this->userWithRole('CEO');
        \Illuminate\Support\Facades\Exceptions::fake();
        $env = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            // Âncora: em produção o gate continua a deixar entrar quem a rota deixa.
            $this->assertTrue(\App\Support\RouteRoleGate::allows($ceo, 'rvs.sync'));

            $this->assertFalse(\App\Support\RouteRoleGate::allows($ceo, 'processes'));
            $this->assertFalse(\App\Support\RouteRoleGate::allows($ceo, 'rota.que.nao.existe'));
        } finally {
            $this->app['env'] = $env;
        }

        \Illuminate\Support\Facades\Exceptions::assertReported(fn (\LogicException $e) => str_contains($e->getMessage(), 'processes'));
        \Illuminate\Support\Facades\Exceptions::assertReported(fn (\LogicException $e) => str_contains($e->getMessage(), 'rota.que.nao.existe'));
    }
}
