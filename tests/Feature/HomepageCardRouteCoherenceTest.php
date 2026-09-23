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
 *   • true  → a rota não pode dar 403 nem 404;
 *   • false → a rota tem de recusar (404) — senão o cartão está a esconder-se
 *             de quem podia entrar, e as duas pontas voltaram a divergir.
 * Um cartão novo com guarda entra no percurso ao ganhar a sua entrada em
 * `routeAccess` e em ROUTE_FOR.
 */
class HomepageCardRouteCoherenceTest extends TestCase
{
    use RefreshDatabase;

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
                    if (in_array($status, [403, 404], true)) {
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

        // Os papéis em causa neste card têm página inicial: não podem ter sido saltados.
        $this->assertNotContains('OperationsDirector', $withoutHomepage);
        $this->assertNotContains('SuperAdmin', $withoutHomepage);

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
        // Não é uma segunda lista: cada papel de ROLES tem de passar a porta de
        // facto (a rota não o recusa). «Passar a porta» e não «200»: em main o
        // Formando passa a porta e rebenta a seguir com 500 ($effectiveUserIds
        // por definir no ramo Trainee) — defeito à parte, registado fora deste
        // card; não é recusa de papel.
        foreach (ReviewProposalsAccess::ROLES as $role) {
            $status = $this->visit($this->userWithRole($role), 'proposal.review')->status();
            $this->assertNotContains($status, [403, 404], "{$role} está em ROLES mas a rota recusa-o ({$status})");
        }
        $this->assertContains('CEO', ReviewProposalsAccess::ROLES);
    }
}
