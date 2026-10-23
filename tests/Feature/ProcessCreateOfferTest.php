<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100369 D18 — o formulário /processos/criar só se oferece a quem o pode
 * gravar. O E2E viu o Consultor abrir o formulário (GET 200), preenchê-lo e
 * levar um 403 sem mensagem no POST. Nada de permissões novas: a lista de
 * cargos do GET passa a ser, na prática, a mesma do POST.
 */
class ProcessCreateOfferTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // O formulário lista os agentes por cargo (User::role([...])): os cargos têm de existir.
        foreach (['CreditManager', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_a_role_that_can_create_gets_the_form(): void
    {
        $this->actingAs($this->user('CreditManager'))
            ->get(route('process.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('ProcessManagement/Create'));
    }

    public function test_the_consultant_is_sent_back_with_a_visible_reason(): void
    {
        $consultant = $this->user('Consultant');

        $this->actingAs($consultant)
            ->get(route('process.create'))
            ->assertRedirect(route('processes'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'proposta de crédito'));
    }

    public function test_the_post_still_refuses_the_consultant(): void
    {
        // Em main o POST passou a ter o middleware de cargo à frente (route
        // web.php, `role:…`): recusa com redirect e a razão em flash (que o D1
        // mostra em toast), já não com 403. O que importa: nada é criado.
        $before = \App\Models\Proposal::count();
        $this->actingAs($this->user('Consultant'))
            ->post(route('process.store'), [])
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame($before, \App\Models\Proposal::count());
    }
}
