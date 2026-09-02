<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\RealEstateLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SeedsAForeignTenant;
use Tests\TestCase;

/**
 * Ownership of a real-estate lead (LF-100150).
 *
 * RealEstateAgentController::updateLead (:148) and ::deleteLead (:183) each
 * carry the same guard:
 *
 *     if ($lead->agent_id !== $user->id) { abort(403, 'Este lead não pertence a si.'); }
 *
 * Both could be deleted on main with the suite still fully green — nothing
 * anywhere referenced RealEstateLead, so the role gate (`role:RealEstateAgent`
 * on the route plus the getRoleNames() check) was the only thing under test,
 * and the role gate says nothing about WHOSE lead it is. Two agents in the
 * fixture is all it takes: agent A editing agent B's lead is the case the
 * guard exists for.
 */
class RealEstateLeadScopeTest extends TestCase
{
    use RefreshDatabase;
    use SeedsAForeignTenant;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('RealEstateAgent', 'web');
    }

    private function agent(string $name = 'Agente Teste'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole('RealEstateAgent');

        return $user;
    }

    private function leadFor(User $agent): RealEstateLead
    {
        $house = House::create([
            'title'         => 'Casa do agente',
            'listing_type'  => 'buy',
            'location'      => 'Rua Teste 1',
            'city'          => 'Lisboa',
            'property_type' => 'apartment',
            'price'         => 300000,
            'bedrooms'      => 2,
            'bathrooms'     => 1,
            'area'          => 90,
            'agent_id'      => $agent->id,
            'is_active'     => true,
        ]);

        return RealEstateLead::create([
            'house_id'     => $house->id,
            'agent_id'     => $agent->id,
            'name'         => 'Cliente Próprio',
            'email'        => 'cliente.proprio@example.invalid',
            'phone'        => '912000000',
            'inquiry_date' => now()->toDateString(),
            'status'       => 'interested',
            'source'       => 'whatsapp_contact',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name'         => 'Nome Alterado',
            'email'        => 'alterado@example.invalid',
            'phone'        => '913000000',
            'inquiry_date' => now()->toDateString(),
            'status'       => 'viewing',
        ], $overrides);
    }

    // ---- updateLead (:148) ----------------------------------------------

    public function test_an_agent_can_update_his_own_lead(): void
    {
        $agent = $this->agent();
        $lead = $this->leadFor($agent);

        $this->actingAs($agent)
            ->put(route('real-estate-agent.leads.update', $lead->id), $this->payload())
            ->assertStatus(302);

        $this->assertSame('Nome Alterado', $lead->fresh()->name);
    }

    public function test_an_agent_cannot_update_another_agents_lead(): void
    {
        $foreign = $this->foreignLead();
        $intruder = $this->agent('Agente Intruso');

        $this->actingAs($intruder)
            ->put(route('real-estate-agent.leads.update', $foreign->id), $this->payload())
            ->assertStatus(403);

        // Untouched: name, email and status all still the other agent's.
        $fresh = $foreign->fresh();
        $this->assertSame(self::FOREIGN_LEAD_NAME, $fresh->name);
        $this->assertSame('lead.foreign@example.invalid', $fresh->email);
        $this->assertSame('interested', $fresh->status);
    }

    /**
     * The guard has to survive an agent who owns leads of his own — the case
     * where "some lead exists for this user" is true but this one is not it.
     */
    public function test_owning_other_leads_does_not_grant_access_to_a_foreign_one(): void
    {
        $foreign = $this->foreignLead();
        $intruder = $this->agent('Agente Com Leads');
        $this->leadFor($intruder);

        $this->actingAs($intruder)
            ->put(route('real-estate-agent.leads.update', $foreign->id), $this->payload())
            ->assertStatus(403);

        $this->assertSame(self::FOREIGN_LEAD_NAME, $foreign->fresh()->name);
    }

    // ---- deleteLead (:183) ----------------------------------------------

    public function test_an_agent_can_delete_his_own_lead(): void
    {
        $agent = $this->agent();
        $lead = $this->leadFor($agent);

        $this->actingAs($agent)
            ->delete(route('real-estate-agent.leads.delete', $lead->id))
            ->assertStatus(302);

        $this->assertDatabaseMissing('real_estate_leads', ['id' => $lead->id]);
    }

    public function test_an_agent_cannot_delete_another_agents_lead(): void
    {
        $foreign = $this->foreignLead();
        $intruder = $this->agent('Agente Intruso');

        $this->actingAs($intruder)
            ->delete(route('real-estate-agent.leads.delete', $foreign->id))
            ->assertStatus(403);

        $this->assertDatabaseHas('real_estate_leads', [
            'id'   => $foreign->id,
            'name' => self::FOREIGN_LEAD_NAME,
        ]);
    }
}
