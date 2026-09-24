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
 *   • false → a rota tem de recusar (404) — senão o cartão está a esconder-se
 *             de quem podia entrar, e as duas pontas voltaram a divergir.
 * Um cartão novo com guarda entra no percurso ao ganhar a sua entrada em
 * `routeAccess` e em ROUTE_FOR.
 */
class HomepageCardRouteCoherenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Papéis do RolesSeeder sem página inicial própria: o percurso salta-os.
     * Lista fechada e ordenada — ver o fim do percurso.
     */
    private const ROLES_WITHOUT_HOMEPAGE = [
        'Inactive',
        'NorthCoordinator',
        'RealEstateManager',
        'SouthCoordinator',
    ];

    /** Entrada de `routeAccess` → a rota que o cartão abre. */
    private const ROUTE_FOR = [
        'reviewProposals' => 'proposal.review',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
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
            ->assertInertia(function (Assert $page) use (&$access) {
                $access = $page->toArray()['props']['routeAccess'] ?? null;
            });
        $this->assertIsArray($access, 'a página inicial não trouxe routeAccess');

        return $access;
    }

    private function visit(User $user, string $routeName): TestResponse
    {
        return $this->actingAs($user)->get(route($routeName));
    }

    public function test_every_role_card_offered_on_the_homepage_is_one_the_route_accepts(): void
    {
        $roles = \Spatie\Permission\Models\Role::pluck('name')->all();
        $this->assertContains('OperationsDirector', $roles);

        $offered = 0;
        $withheld = 0;
        $divergences = [];

        $withoutHomepage = [];

        foreach ($roles as $role) {
            // Um papel sem página inicial não tem cartões para oferecer (e a
            // página inicial rebenta-lhe à parte — fora deste card).
            $page = $role === 'SuperAdmin' ? 'CEO' : $role;
            if (! file_exists(resource_path("js/Pages/Homepage/{$page}.jsx"))) {
                $withoutHomepage[] = $role;
                continue;
            }

            $user = $this->userWithRole($role);
            $access = $this->routeAccessOnHomepage($user);

            $this->assertSame(array_keys(self::ROUTE_FOR), array_keys($access),
                'routeAccess ganhou/perdeu uma entrada: acrescente-a a ROUTE_FOR para o percurso a cobrir');

            foreach ($access as $card => $drawn) {
                $status = $this->visit($user, self::ROUTE_FOR[$card])->status();
                if ($drawn) {
                    $offered++;
                    // Tem de ABRIR: 2xx. Um 500 também é um cartão que mente
                    // (foi o caso do Formando, com $effectiveUserIds por definir).
                    if ($status < 200 || $status >= 300) {
                        $divergences[] = "{$role}: cartão {$card} desenhado, rota devolve {$status}";
                    }
                } else {
                    $withheld++;
                    if ($status !== 404) {
                        $divergences[] = "{$role}: cartão {$card} escondido, mas a rota deixa entrar ({$status})";
                    }
                }
            }
        }

        // Os saltados são EXATAMENTE estes (a página inicial rebenta-lhes à
        // parte, fora deste card). Um papel novo sem página, ou um destes que
        // ganhe página, muda a lista e o teste pára: o salto nunca é silencioso.
        sort($withoutHomepage);
        $this->assertSame(self::ROLES_WITHOUT_HOMEPAGE, $withoutHomepage,
            'mudou o conjunto de papéis sem resources/js/Pages/Homepage/<Papel>.jsx — '
            .'um papel sem página não é percorrido; atualize ROLES_WITHOUT_HOMEPAGE só depois de decidir o que ele vê');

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
            // LF-1374 (4a3a7f86e) abriu a rota ao Coordenador Nacional: o cartão
            // fica, porque a rota deixa entrar.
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
            // Dois papéis que a rota serve, com ramos de dados diferentes.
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
}
