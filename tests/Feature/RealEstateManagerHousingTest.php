<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100326 (revisão) — o Gestor(a) de Imobiliário na gestão de imóveis,
 * para lá das páginas que os cartões abrem (essas estão no
 * HomepagePerRoleTest). O papel vai ser a base das tarefas do Imobiliário
 * (LF-1148): entra, vê as casas de TODOS os agentes, abre criar/editar e
 * aprova/rejeita — a ação que só os gestores têm. O contraste é o Agente
 * Imobiliário (mesma guarda de rota, sem aprovação, só as suas casas) e o
 * Consultor (a guarda recusa-o).
 */
class RealEstateManagerHousingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function pendingHouseOf(User $agent, string $title): House
    {
        return House::create([
            'title' => $title,
            'listing_type' => 'buy',
            'location' => 'Rua de Teste 1',
            'city' => 'Tomar',
            'property_type' => 'apartment',
            'price' => 185000,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'area' => 84,
            'agent_id' => $agent->id,
            'status' => 'pending',
            'is_active' => false,
        ]);
    }

    /** @return string[] títulos da listagem /admin/imoveis vista por $user */
    private function listedTitles(User $user): array
    {
        $titles = null;
        $this->actingAs($user)->get(route('admin.houses.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$titles) {
                $page->component('Admin/Houses/Index');
                $titles = array_column($page->toArray()['props']['houses'], 'title');
            });

        return $titles;
    }

    public function test_manager_sees_every_agents_houses_and_opens_create_and_edit(): void
    {
        $agentA = $this->userWithRole('RealEstateAgent');
        $agentB = $this->userWithRole('RealEstateAgent');
        $houseA = $this->pendingHouseOf($agentA, 'Casa do agente A');
        $this->pendingHouseOf($agentB, 'Casa do agente B');

        $manager = $this->userWithRole('RealEstateManager');

        // Âncora: o gestor vê as duas casas, de dois agentes diferentes.
        $this->assertEqualsCanonicalizing(['Casa do agente A', 'Casa do agente B'], $this->listedTitles($manager));
        // Contraste: o agente A só vê a sua — a listagem filtra por papel.
        $this->assertSame(['Casa do agente A'], $this->listedTitles($agentA));

        $this->actingAs($manager)->get(route('admin.houses.create'))->assertOk();
        $this->actingAs($manager)->get(route('admin.houses.edit', $houseA->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Houses/Edit')
                ->where('house.id', $houseA->id));
    }

    public function test_manager_approves_and_rejects_while_the_agent_cannot(): void
    {
        $agent = $this->userWithRole('RealEstateAgent');
        $toApprove = $this->pendingHouseOf($agent, 'Para aprovar');
        $toReject = $this->pendingHouseOf($agent, 'Para rejeitar');
        $manager = $this->userWithRole('RealEstateManager');

        // Âncora: o gestor aprova — a casa fica aprovada e ativa.
        $this->actingAs($manager)->post(route('admin.houses.approve', $toApprove->id))->assertRedirect();
        $toApprove->refresh();
        $this->assertSame('approved', $toApprove->status);
        $this->assertTrue((bool) $toApprove->is_active);

        // Contraste: o agente passa a guarda da rota, mas não aprova a sua casa.
        $this->actingAs($agent)->post(route('admin.houses.approve', $toReject->id))->assertForbidden();
        $this->assertSame('pending', $toReject->fresh()->status);

        $this->actingAs($manager)->post(route('admin.houses.reject', $toReject->id))->assertRedirect();
        $this->assertSame('rejected', $toReject->fresh()->status);
    }

    public function test_the_route_guard_refuses_a_role_outside_housing_management(): void
    {
        // Âncora: a mesma rota abre ao gestor.
        $this->actingAs($this->userWithRole('RealEstateManager'))
            ->get(route('admin.real-estate.settings'))->assertOk();

        $consultant = $this->userWithRole('Consultant');
        foreach (['admin.houses.index', 'admin.real-estate.settings', 'admin.real-estate.analytics'] as $name) {
            $this->actingAs($consultant)->get(route($name))->assertRedirect(route('homepage'));
        }
    }
}
