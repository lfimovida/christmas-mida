<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-1574 — o Coordenador Nacional entra no /painel com o "em breve" ligado.
 *
 * Em prod DASHBOARDS_AVAILABLE=false: só o CEO, a Gestora de Crédito e a
 * Diretora Financeira passavam o interruptor, e o Coordenador Nacional era
 * mandado para coming-soon. O André (02/11) pediu-o para ele, e só para ele:
 * o interruptor fica desligado para os outros coordenadores e consultores.
 *
 * A exceção só salta o "em breve". O que ele abre continua a ser o mapa do
 * DashboardAccess (corre antes), e os separadores national-coordinator.blocked
 * continuam a mandá-lo para a página inicial.
 */
class NationalCoordinatorDashboardsComingSoonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);

        config(['lf.dashboards_available' => false]);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create([
            'is_interno' => true,
            'can_access_insurance' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_the_national_coordinator_opens_the_panel_and_the_wallets_with_the_switch_off(): void
    {
        $user = $this->userWithRole('NationalCoordinator');

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index'));

        $this->actingAs($user)->get(route('dashboard.wallets'))
            ->assertOk();
    }

    /**
     * @dataProvider stillComingSoonRoles
     */
    public function test_other_coordinators_and_consultants_still_get_coming_soon(string $role): void
    {
        $this->actingAs($this->userWithRole($role))->get(route('dashboard'))
            ->assertRedirect(route('coming-soon', ['feature' => 'Dashboard']));
    }

    public static function stillComingSoonRoles(): array
    {
        return [
            'Coordenador' => ['Coordinator'],
            'Consultor' => ['Consultant'],
            'Coordenadora Administrativa' => ['AdministrativeCoordinator'],
        ];
    }

    public function test_the_blocked_tabs_still_send_the_national_coordinator_home(): void
    {
        $user = $this->userWithRole('NationalCoordinator');

        foreach (['dashboard.analyse', 'dashboard.leads', 'dashboard.contracts'] as $name) {
            $this->actingAs($user)->get(route($name))
                ->assertRedirect(route('homepage'));
        }
    }

    /**
     * A exceção não abre separadores: onde o mapa do DashboardAccess o recusa,
     * continua a recusá-lo com o interruptor desligado.
     */
    public function test_the_exemption_does_not_widen_what_the_national_coordinator_opens(): void
    {
        $user = $this->userWithRole('NationalCoordinator');

        // /painel/equipa manda-o para /painel (LF-1504), como com o interruptor ligado.
        $this->actingAs($user)->get(route('dashboard.team'))
            ->assertRedirect(route('dashboard'));
    }
}
