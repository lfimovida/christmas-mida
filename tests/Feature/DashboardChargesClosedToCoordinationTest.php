<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1485 — /painel/cobrancas respondia 200 com a página vazia ao Coordenador,
 * cujo dashboard não tem o separador «Cobranças». Vai para casa, como os
 * outros separadores fechados; o CEO continua a abrir.
 */
class DashboardChargesClosedToCoordinationTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['can_access_insurance' => true, 'is_interno' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** Os papéis cujo dashboard não desenha o separador «Cobranças» (Pages/Dashboard/Index.jsx). */
    public function test_os_papeis_sem_separador_cobrancas_vao_para_casa(): void
    {
        foreach ([
            'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator',
            'AdministrativeCoordinator', 'MarketingDirector', 'CreditManager',
        ] as $role) {
            $this->actingAs($this->person($role))
                ->get('/painel/cobrancas')
                ->assertRedirect(route('dashboard'));
        }
    }

    /** Os que têm o separador continuam a abri-lo. */
    public function test_os_papeis_com_separador_cobrancas_continuam_a_abri_lo(): void
    {
        foreach (['CEO', 'FinancialDirector', 'OperationsDirector', 'TeamDirector', 'JuniorDistrictDirector', 'Consultant'] as $role) {
            $this->actingAs($this->person($role))
                ->get('/painel/cobrancas')
                ->assertOk();
        }
    }
}
