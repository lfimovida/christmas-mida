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

    public function test_a_coordenacao_e_mandada_para_casa_em_cobrancas(): void
    {
        foreach (['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator'] as $role) {
            $this->actingAs($this->person($role))
                ->get(route('dashboard.charges'))
                ->assertRedirect(route('dashboard'));
        }
    }

    public function test_o_coordenador_nao_recebe_200_em_cobrancas(): void
    {
        $this->actingAs($this->person('Coordinator'))
            ->get('/painel/cobrancas')
            ->assertStatus(302);
    }

    public function test_o_ceo_continua_a_abrir_cobrancas(): void
    {
        $this->actingAs($this->person('CEO'))
            ->get('/painel/cobrancas')
            ->assertOk();
    }
}
