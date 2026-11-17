<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Coordenador Nacional has no «Área Administrativa», «Área de Marketing»
 * or «Geral» on the homepage, and the pages behind their cards may not open
 * by URL either (NationalCoordinatorBlockedRoutes). «Rever Propostas» is
 * decided by its own rule (ReviewProposalsAccess), which serves the role again
 * since LF-1503 — covered in HomepageCardRouteCoherenceTest.
 */
class NationalCoordinatorBlockedRoutesTest extends TestCase
{
    use RefreshDatabase;

    /** Route name → parameters. */
    private const BLOCKED = [
        'dashboard.analyse' => [],
        'dashboard.contracts' => [],
        'ranking.index' => [],
        'documents' => [],
        'documents.view' => ['id' => 1],
        'documents.download' => ['id' => 1],
        'calendar' => [],
        'dashboard.leads' => [],
        'post-training-followup.index' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_every_blocked_page_sends_the_national_coordinator_home(): void
    {
        $nc = $this->userWithRole('NationalCoordinator');

        foreach (self::BLOCKED as $route => $params) {
            $this->actingAs($nc)
                ->get(route($route, $params))
                ->assertRedirect(route('homepage'), "{$route} abriu ao Coordenador Nacional");
        }
    }

    public function test_the_homepage_tells_the_cards_the_same(): void
    {
        $this->actingAs($this->userWithRole('NationalCoordinator'))
            ->get(route('homepage'))
            ->assertInertia(fn ($page) => $page
                // LF-1503 — «Rever Propostas» is not on this list.
                ->where('routeAccess.reviewProposals', true)
                ->where('routeAccess.ranking', false)
                ->where('routeAccess.documents', false)
                ->where('routeAccess.calendar', false)
                ->where('routeAccess.dashboardLeads', false)
            );
    }

    public function test_the_regional_coordinator_keeps_the_shared_pages(): void
    {
        $coordinator = $this->userWithRole('Coordinator');

        foreach (['ranking.index', 'documents', 'calendar'] as $route) {
            $this->actingAs($coordinator)->get(route($route))->assertOk();
        }

        $this->actingAs($coordinator)
            ->get(route('homepage'))
            ->assertInertia(fn ($page) => $page
                ->where('routeAccess.ranking', true)
                ->where('routeAccess.documents', true)
                ->where('routeAccess.calendar', true)
            );
    }
}
