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
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1795 / LF-100269 — o SuperAdmin herda o painel do CEO (decisão do André,
 * 22/09).
 *
 * A metade do ecrã (o Index.jsx desenha o CEODashboard para o SuperAdmin e cada
 * rota abre um corpo) está em tests/js/dashboardRouteDrawsPanel.test.mjs. Esta
 * é a metade do servidor: as 8 rotas que o mapa abre ao SuperAdmin respondem
 * 200 com a página do painel e a referência certa, e o servidor manda-lhe a
 * lista do que lhe é recusado (deniedDashboardPanels), que o CEODashboard usa
 * para não desenhar Equipa, C's, DE's, DDJ's e Fecho do mês.
 */
class SuperAdminDashboardPanelsTest extends TestCase
{
    use RefreshDatabase;

    /** rota => reference que o controlador manda à página */
    private const SUPERADMIN_ROUTES = [
        'dashboard.analyse' => 'analyse',
        'dashboard.contracts' => 'contracts',
        'dashboard.payments' => 'payments',
        'dashboard.expenses' => 'expenses',
        'dashboard.total' => 'total',
        'dashboard.credit' => 'credit',
        'dashboard.wallets' => 'wallets',
        'dashboard.production' => 'production',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_interno' => true, 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** O que o mapa recusa ao papel, filtrado como o HandleInertiaRequests filtra. */
    private function expectedDenied(string $role): array
    {
        return array_keys(array_filter(
            DashboardAccess::ROUTE_ROLES,
            fn (array $roles, string $name) => Route::has($name) && ! in_array($role, $roles, true),
            ARRAY_FILTER_USE_BOTH
        ));
    }

    public function test_a_lista_de_rotas_do_superadmin_e_a_do_mapa(): void
    {
        $granted = array_keys(array_filter(
            DashboardAccess::ROUTE_ROLES,
            fn (array $roles) => in_array('SuperAdmin', $roles, true)
        ));
        sort($granted);
        $mine = array_keys(self::SUPERADMIN_ROUTES);
        sort($mine);

        $this->assertSame($granted, $mine,
            'O mapa passou a abrir (ou fechar) outra rota ao SuperAdmin: rever esta lista e o painel.');
    }

    public function test_cada_rota_aberta_ao_superadmin_responde_com_o_painel_e_a_lista_do_que_lhe_e_recusado(): void
    {
        $superAdmin = $this->userWithRole('SuperAdmin');
        $denied = $this->expectedDenied('SuperAdmin');

        // Âncora: os separadores que o CEODashboard tem de esconder ao SuperAdmin.
        foreach (['dashboard.team', 'dashboard.cs', 'dashboard.des', 'dashboard.ddjs'] as $tab) {
            $this->assertContains($tab, $denied);
        }

        foreach (self::SUPERADMIN_ROUTES as $name => $reference) {
            $params = $name === 'dashboard.wallets' ? ['mode' => 'god'] : [];

            $this->actingAs($superAdmin)->get(route($name, $params))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('Dashboard/Index')
                    ->where('role', 'SuperAdmin')
                    ->where('reference', $reference)
                    ->where('deniedDashboardPanels', $denied)
                    ->etc());
        }
    }

    public function test_o_ceo_continua_sem_nada_recusado_no_painel(): void
    {
        $this->actingAs($this->userWithRole('CEO'))->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Index')
                ->where('deniedDashboardPanels', [])
                ->etc());
    }

    public function test_a_lista_continua_a_nao_ir_para_paginas_fora_do_painel_e_da_pagina_inicial(): void
    {
        $this->actingAs($this->userWithRole('SuperAdmin'))->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deniedDashboardPanels', null)
                ->etc());
    }
}
