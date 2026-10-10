<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1156 — o separador «Simulações Públicas» (/simulacoes?tab=public) tem de
 * devolver o componente Inertia com as simulações públicas E o public_token de
 * cada uma (a página liga à vista pública por esse token). Sem o token a página
 * em React lançava ao compor a ligação e ficava em branco.
 */
class SimulationsPublicTabTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_public_tab_returns_public_simulations_with_their_token(): void
    {
        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        $public = Simulation::create([
            'simulation_type' => 'health',
            'form_data' => [],
            'is_public' => true,
            'email' => null,
            'phone' => null,
            'wants_contact' => false,
        ]);
        Simulation::create(['simulation_type' => 'vp', 'user_id' => $ceo->id, 'form_data' => []]);

        $this->actingAs($ceo)->get(route('simulations.index', ['tab' => 'public']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Simulations/Index')
                ->where('activeTab', 'public')
                ->has('simulations.data', 1)
                ->where('simulations.data.0.id', $public->id)
                ->where('simulations.data.0.public_token', $public->public_token)
            );
    }

    public function test_my_tab_is_the_default(): void
    {
        $user = User::factory()->create(['can_access_insurance' => true]);

        $this->actingAs($user)->get(route('simulations.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Simulations/Index')
                ->where('activeTab', 'my')
            );
    }
}
