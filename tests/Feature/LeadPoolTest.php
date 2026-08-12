<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Centro de Leads da L&F pool mechanics (XD): distribution / "apanhar", the
 * per-consultant "Máximo de leads" cap, and the "não atendeu" → Resgatadas flow.
 */
class LeadPoolTest extends TestCase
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

    private function poolLead(array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'source' => 'centro_lf',
            'name' => 'Pool Lead',
            'phone' => '910000000',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'pool',
        ], $overrides));
    }

    // --- Distribution / apanhar -----------------------------------------

    public function test_consultant_apanha_pool_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($consultant)
            ->post(route('leads.claim', $lead->id))
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
        $this->assertNotNull($lead->distributed_at);
    }

    public function test_apanhar_enforces_max_active_pool_cap(): void
    {
        $consultant = $this->makeUser('Consultant');

        // Fill the consultant up to the cap with active distributed pool leads.
        for ($i = 0; $i < Lead::MAX_ACTIVE_POOL_LEADS; $i++) {
            $this->poolLead([
                'phone' => '9100001' . $i,
                'pool_state' => 'distributed',
                'assigned_consultant_id' => $consultant->id,
            ]);
        }
        $this->assertSame(Lead::MAX_ACTIVE_POOL_LEADS, Lead::activePoolLeadCount($consultant->id));

        $extra = $this->poolLead(['phone' => '910999999']);

        $this->actingAs($consultant)
            ->post(route('leads.claim', $extra->id))
            ->assertStatus(422);

        $this->assertNull($extra->fresh()->assigned_consultant_id);
    }

    public function test_won_or_lost_pool_leads_do_not_count_against_cap(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->poolLead(['pool_state' => 'distributed', 'assigned_consultant_id' => $consultant->id, 'status' => 'ganho']);
        $this->poolLead(['pool_state' => 'distributed', 'assigned_consultant_id' => $consultant->id, 'status' => 'perdido']);

        $this->assertSame(0, Lead::activePoolLeadCount($consultant->id));
        $this->assertTrue(Lead::canHoldMorePoolLeads($consultant->id));
    }

    public function test_director_distributes_pool_lead_to_consultant(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($ceo)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    public function test_consultant_cannot_distribute(): void
    {
        $consultant = $this->makeUser('Consultant');
        $other = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($consultant)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $other->id])
            ->assertStatus(403);
    }

    // --- 1ª tentativa / não atendeu / resgatada -------------------------

    public function test_first_attempt_is_stamped(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->post(route('leads.attempt', $lead->id), ['outcome' => 'atendeu'])
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame(1, $lead->attempt_count);
        $this->assertNotNull($lead->first_attempt_at);
        $this->assertSame('atendeu', $lead->contact_outcome);
        // A successful first contact moves a brand-new lead forward.
        $this->assertSame('contactado', $lead->status);
    }

    public function test_nao_atendeu_after_max_attempts_resgata_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id,
        ]);

        for ($i = 0; $i < Lead::MAX_ATTEMPTS; $i++) {
            $this->actingAs($consultant)
                ->post(route('leads.attempt', $lead->id), ['outcome' => 'nao_atendeu'])
                ->assertRedirect();
        }

        $lead->refresh();
        $this->assertSame('resgatada', $lead->pool_state);
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertNotNull($lead->resgatada_at);
        $this->assertTrue($lead->isResgatada());
        $this->assertSame('resgatadas', $lead->origin());
    }

    public function test_rescue_returns_lead_to_pool_and_allows_redistribution(): void
    {
        $ceo = $this->makeUser('CEO');
        $first = $this->makeUser('Consultant');
        $second = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $first->id,
        ]);

        // Director rescues it.
        $this->actingAs($ceo)->post(route('leads.rescue', $lead->id))->assertRedirect();
        $lead->refresh();
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertSame('resgatada', $lead->pool_state);
        $this->assertTrue($lead->isAvailableInPool());

        // A resgatada lead can be redistributed and STILL reads as resgatada.
        $this->actingAs($ceo)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $second->id])
            ->assertRedirect();
        $lead->refresh();
        $this->assertSame($second->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
        $this->assertTrue($lead->isResgatada());
        $this->assertSame('resgatadas', $lead->origin());
    }

    // --- Origin filter + pool visibility --------------------------------

    public function test_pool_lead_is_visible_to_any_consultant(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead(); // owned by nobody, in pool

        // Even though it is neither owned nor assigned to them, the detail loads.
        $this->actingAs($consultant)
            ->get(route('leads.show', $lead->id))
            ->assertOk();
    }

    public function test_origin_filter_resgatadas_only_shows_recovered_leads(): void
    {
        $ceo = $this->makeUser('CEO');
        $active = $this->poolLead(['name' => 'Ativa']);
        $recovered = $this->poolLead(['name' => 'Recuperada', 'pool_state' => 'resgatada', 'resgatada_at' => now()]);

        $this->actingAs($ceo)
            ->get(route('leads.index', ['origin' => 'resgatadas']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Index')
                ->where('leads', fn ($leads) => collect($leads)->pluck('name')->all() === ['Recuperada'])
            );
    }

    public function test_priority_and_rating_quick_toggle(): void
    {
        $ceo = $this->makeUser('CEO');
        $lead = $this->poolLead();

        $this->actingAs($ceo)
            ->patch(route('leads.flags', $lead->id), ['priority_flag' => true, 'rating' => 3])
            ->assertRedirect();

        $lead->refresh();
        $this->assertTrue($lead->priority_flag);
        $this->assertSame(3, $lead->rating);
    }
}
