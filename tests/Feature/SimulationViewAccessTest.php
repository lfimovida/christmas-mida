<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * LF-100769 — `simulacoes/{id}/ver` abria qualquer simulação do site (pública,
 * sem dono) a quem tivesse acesso a seguros, e os ids são sequenciais: o email,
 * o telefone e o NIF de cada visitante do site, para quem fosse percorrendo os
 * números. O detalhe segue agora a regra da lista (indexSimulations): o dono;
 * numa simulação pública sem dono, as direções (CEO, MarketingDirector,
 * OperationsDirector), a quem está atribuída, ou quem trabalha a lead que ela
 * criou (Centro de Leads, LF-100249; uma lead do pool ou sem dono não conta).
 * Os outros levam 404, como um id que não existe.
 */
class SimulationViewAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        // The Lead Centre reads the whole role list (structure scopes).
        foreach ([
            'SuperAdmin', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);
        $user->forceFill(['can_access_insurance' => true])->save();

        return $user->fresh();
    }

    private function publicSimulation(array $attributes = []): Simulation
    {
        return Simulation::create($attributes + [
            'simulation_type' => 'vp',
            'is_public' => true,
            'email' => 'visitante@exemplo.pt',
            'phone' => '912345678',
            'form_data' => ['numberOfInsurances' => 1, 'capital' => 150000],
            'premium_total' => 10.5,
        ]);
    }

    private function open(User $user, int $id)
    {
        return $this->actingAs($user)->get(route('simulation.view', $id));
    }

    public function test_a_consultant_or_trainee_cannot_open_someone_elses_public_simulation_by_id(): void
    {
        $simulation = $this->publicSimulation();

        foreach (['Consultant', 'Trainee', 'CreditManager', 'NationalCoordinator'] as $role) {
            $this->open($this->user($role), $simulation->id)->assertNotFound();
        }
    }

    public function test_the_refusal_looks_like_an_id_that_does_not_exist(): void
    {
        $simulation = $this->publicSimulation();
        $consultant = $this->user('Consultant');

        $this->open($consultant, $simulation->id)->assertNotFound();
        $this->open($consultant, $simulation->id + 1000)->assertNotFound();
    }

    public function test_directors_open_every_public_simulation(): void
    {
        $simulation = $this->publicSimulation();

        foreach (['CEO', 'MarketingDirector', 'OperationsDirector'] as $role) {
            $this->open($this->user($role), $simulation->id)->assertOk();
        }
    }

    public function test_the_person_it_is_assigned_to_opens_it_and_nobody_else(): void
    {
        $assigned = $this->user('Consultant');
        $other = $this->user('Consultant');
        $simulation = $this->publicSimulation(['assigned_id' => $assigned->id]);

        $this->open($assigned, $simulation->id)->assertOk();
        $this->open($other, $simulation->id)->assertNotFound();
    }

    public function test_the_consultant_working_its_lead_opens_it_but_a_pool_or_unowned_lead_does_not_count(): void
    {
        $worker = $this->user('Consultant');
        $other = $this->user('Consultant');

        $worked = Lead::create(['name' => 'Visitante', 'email' => 'visitante@exemplo.pt', 'source' => 'pessoal', 'interest' => 'seguro', 'owner_id' => $worker->id, 'assigned_consultant_id' => $worker->id]);
        $simulation = $this->publicSimulation(['lead_id' => $worked->id]);
        $this->open($worker, $simulation->id)->assertOk();
        $this->open($other, $simulation->id)->assertNotFound();

        // Uma lead sem dono é visível a todos no Centro de Leads, mas isso não abre
        // a simulação (era o buraco: todas as leads do site nascem sem dono).
        $unowned = Lead::create(['name' => 'Outro', 'email' => 'outro@exemplo.pt', 'source' => 'pessoal', 'interest' => 'seguro']);
        $unownedSimulation = $this->publicSimulation(['lead_id' => $unowned->id, 'email' => 'outro@exemplo.pt']);
        $this->open($worker, $unownedSimulation->id)->assertNotFound();
    }

    public function test_company_wide_roles_do_not_open_a_simulation_through_an_unowned_lead(): void
    {
        // Every site simulation with a contact creates an unowned lead (captureSimulationLead);
        // the company-wide Lead Centre roles see that lead, but not the simulation's NIF/form_data.
        $unowned = Lead::create(['name' => 'Visitante', 'email' => 'visitante@exemplo.pt', 'source' => 'pessoal', 'interest' => 'seguro']);
        $simulation = $this->publicSimulation(['lead_id' => $unowned->id]);

        foreach (['CreditManager', 'NationalCoordinator', 'AdministrativeCoordinator', 'Coordinator', 'FinancialDirector'] as $role) {
            $this->open($this->user($role), $simulation->id)->assertNotFound();
        }
    }

    public function test_the_lead_page_offers_the_link_only_to_who_can_open_it(): void
    {
        $worker = $this->user('Consultant');
        $lead = Lead::create(['name' => 'Visitante', 'email' => 'visitante@exemplo.pt', 'source' => 'pessoal', 'interest' => 'seguro', 'owner_id' => $worker->id, 'assigned_consultant_id' => $worker->id]);
        $simulation = $this->publicSimulation(['lead_id' => $lead->id]);

        $canView = fn (User $u) => $this->actingAs($u)->get(route('leads.show', $lead->id))
            ->assertOk()->viewData('page')['props']['lead']['simulations'][0]['can_view'];

        $this->assertTrue($canView($worker));
        $this->assertTrue($canView($this->user('CEO')));

        // The link and the page agree.
        $this->open($worker, $simulation->id)->assertOk();
    }

    public function test_the_lead_page_with_several_simulations_does_not_lazy_load_their_lead(): void
    {
        // LF-1806 — with two or more simulations on the lead, a consultant (not a
        // director, not the assignee) made viewableBy lazy-load [lead]: HTTP 500.
        $worker = $this->user('Consultant');
        $other = $this->user('Consultant');
        $lead = Lead::create(['name' => 'Visitante', 'email' => 'visitante@exemplo.pt', 'source' => 'pessoal', 'interest' => 'seguro', 'owner_id' => $worker->id, 'assigned_consultant_id' => $worker->id]);
        $this->publicSimulation(['lead_id' => $lead->id]);
        $this->publicSimulation(['lead_id' => $lead->id]);

        $simulations = $this->actingAs($worker)->get(route('leads.show', $lead->id))
            ->assertOk()->viewData('page')['props']['lead']['simulations'];
        $this->assertCount(2, $simulations);
        $this->assertTrue(collect($simulations)->every(fn ($s) => $s['can_view'] === true));

        // Someone outside the lead's structure still does not get the page.
        $this->actingAs($other)->get(route('leads.show', $lead->id))->assertForbidden();
    }

    public function test_a_private_simulation_opens_only_for_its_owner(): void
    {
        $owner = $this->user('Consultant');
        $simulation = Simulation::create([
            'simulation_type' => 'vp', 'is_public' => false, 'user_id' => $owner->id,
            'form_data' => ['numberOfInsurances' => 1], 'premium_total' => 9,
        ]);

        $this->open($owner, $simulation->id)->assertOk();
        $this->open($this->user('Consultant'), $simulation->id)->assertNotFound();
        $this->open($this->user('CEO'), $simulation->id)->assertNotFound();
    }
}
