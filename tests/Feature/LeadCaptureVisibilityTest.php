<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Services\LeadCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A lead nobody owns must be visible to EVERY user.
 *
 * Leads captured from the public entry points arrive with no owner and no
 * assigned consultant. They used to match no branch of the visibility scope, so
 * only the company-wide roles ever saw them — the consultants and managers who
 * actually work leads never did. They now land in the central pool, and the
 * scope also covers any ownerless lead outright, so nothing can fall off every
 * board.
 *
 * Also pins the pool-recovery rule to `pool_state` rather than to `source`:
 * `source` is editable on the detail screen, so keying the rule on it let a
 * consultant move a pool lead beyond the reach of "Resgatar" for good.
 */
class LeadCaptureVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** The ids the board hands this user. */
    private function boardLeadIds(User $user): array
    {
        $response = $this->actingAs($user)->get(route('leads.index'));
        $response->assertOk();

        return collect($response->viewData('page')['props']['leads'])->pluck('id')->all();
    }

    private function captureFromSite(string $phone = '912000001'): Lead
    {
        $lead = LeadCaptureService::capture([
            'source' => 'microsite',
            'interest' => 'financiamento',
            'name' => 'Cliente do Site',
            'email' => 'cliente' . $phone . '@exemplo.pt',
            'phone' => $phone,
        ]);

        $this->assertNotNull($lead, 'capture() returned null');

        return $lead->refresh();
    }

    // --- Visibility -------------------------------------------------------

    public function test_a_captured_lead_lands_in_the_pool_with_no_owner(): void
    {
        $lead = $this->captureFromSite();

        $this->assertNull($lead->owner_id);
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertTrue($lead->isAvailableInPool());
    }

    public function test_a_captured_lead_is_visible_to_a_consultant(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->captureFromSite('912000002');

        $this->assertContains($lead->id, $this->boardLeadIds($consultant));
        $this->actingAs($consultant)->get(route('leads.show', $lead->id))->assertOk();
    }

    public function test_a_captured_lead_is_visible_to_a_manager_and_to_the_ceo(): void
    {
        $director = $this->makeUser('TeamDirector');
        $ceo = $this->makeUser('CEO');
        $lead = $this->captureFromSite('912000003');

        $this->assertContains($lead->id, $this->boardLeadIds($director));
        $this->assertContains($lead->id, $this->boardLeadIds($ceo));
    }

    public function test_a_consultant_can_claim_a_captured_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->captureFromSite('912000004');

        $this->actingAs($consultant)
            ->post(route('leads.claim', $lead->id))
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    public function test_a_capture_that_already_has_a_consultant_stays_out_of_the_pool(): void
    {
        $agent = $this->makeUser('RealEstateAgent');

        $lead = LeadCaptureService::capture([
            'source' => 'imobiliario',
            'interest' => 'imobiliario',
            'name' => 'Interesse num imóvel',
            'phone' => '912000005',
            'assigned_consultant_id' => $agent->id,
        ]);

        $lead->refresh();
        $this->assertSame($agent->id, $lead->assigned_consultant_id);
        $this->assertNotSame('pool', $lead->pool_state);
        $this->assertFalse($lead->isAvailableInPool());
    }

    public function test_releasing_an_assignment_does_not_hide_the_lead(): void
    {
        $consultantA = $this->makeUser('Consultant');
        $consultantB = $this->makeUser('Consultant');

        $lead = Lead::create([
            'source' => 'centro_lf',
            'name' => 'Lead do Centro',
            'phone' => '912000006',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultantA->id,
        ]);

        $this->actingAs($consultantA)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => ''])
            ->assertRedirect();

        $lead->refresh();
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertContains($lead->id, $this->boardLeadIds($consultantA));
        $this->assertContains($lead->id, $this->boardLeadIds($consultantB));
    }

    // --- Recovery keys off pool_state, not the editable source -------------

    public function test_changing_the_origin_does_not_put_a_pool_lead_beyond_rescue(): void
    {
        $consultant = $this->makeUser('Consultant');
        $ceo = $this->makeUser('CEO');

        $lead = Lead::create([
            'source' => 'centro_lf',
            'name' => 'Lead do Centro',
            'phone' => '912000007',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)->put(route('leads.update', $lead->id), [
            'name' => $lead->name,
            'phone' => $lead->phone,
            'source' => 'pessoal',
            'interest' => 'seguro',
            'status' => 'novo',
        ])->assertRedirect();

        $this->actingAs($ceo)
            ->post(route('leads.rescue', $lead->id))
            ->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertSame('resgatada', $lead->pool_state);
        $this->assertNotNull($lead->resgatada_at);
    }

    public function test_the_automatic_rescue_survives_an_origin_change(): void
    {
        $consultant = $this->makeUser('Consultant');

        $lead = Lead::create([
            'source' => 'pessoal', // already relabelled by the consultant
            'name' => 'Lead do Centro',
            'phone' => '912000008',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id,
        ]);

        for ($i = 0; $i < Lead::MAX_ATTEMPTS; $i++) {
            $this->actingAs($consultant)->post(route('leads.attempt', $lead->id), [
                'outcome' => 'nao_atendeu',
            ])->assertRedirect();
        }

        $lead->refresh();
        $this->assertNotNull($lead->resgatada_at);
        $this->assertNull($lead->assigned_consultant_id);
    }

    public function test_a_personal_lead_still_cannot_be_pushed_into_the_pool(): void
    {
        $consultant = $this->makeUser('Consultant');

        $lead = Lead::create([
            'source' => 'pessoal',
            'name' => 'Lead pessoal',
            'phone' => '912000009',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'none',
            'owner_id' => $consultant->id,
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->post(route('leads.rescue', $lead->id))
            ->assertSessionHasErrors('pool');

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('none', $lead->pool_state);
    }
}
