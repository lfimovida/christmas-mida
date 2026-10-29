<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-1504 — o cartão «Dashboard Comercial» do Coordenador Nacional abre /painel.
 *
 * A metade do ecrã é tests/js/homepageNationalCoordinatorDashboardCard.test.mjs
 * (o cartão para `dashboard` e nenhum para `dashboard.team`). Aqui prova-se que
 * a rota do cartão abre ao papel, e que /painel/equipa — o destino antigo —
 * continua fechado (o cartão não abre uma área nova).
 */
class NationalCoordinatorDashboardCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function nationalCoordinator(): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole('NationalCoordinator');

        return $user;
    }

    public function test_the_route_the_card_opens_is_open_to_the_national_coordinator(): void
    {
        $user = $this->nationalCoordinator();

        $this->actingAs($user)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Homepage/NationalCoordinator')
                // O cartão antigo continua escondido: o papel não abre o separador Equipa.
                ->where('routeAccess.dashboardTeam', false));

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index'));
    }

    public function test_the_card_does_not_open_the_team_panel_or_the_analysis_areas(): void
    {
        $user = $this->nationalCoordinator();

        $this->actingAs($user)->get(route('dashboard.team'))->assertRedirect(route('dashboard'));
        // Análise / Leads / Contratos ficam cortados (decisão de 22/10).
        $this->actingAs($user)->get(route('dashboard.analyse'))->assertRedirect();
    }
}
