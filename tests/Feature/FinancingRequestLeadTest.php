<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\User;
use App\Notifications\NewFinancingRequestLeadNotification;
use App\Services\LeadCaptureService;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\ProposalStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100248 — the public financing form (/financiamento) creates a LEAD, not a
 * credit process.
 *
 * Client report: the submission created a process straight away and sent the
 * RGPD request to the visitor. A contact left on the site is commercial
 * interest: it enters the Lead Centre pool, visible to every user like any
 * other unowned lead (LF-100251, general pool rule — the 17/09 management-only
 * carve-out was reverted the same day), and becomes a process only when
 * someone converts it — which is when the RGPD request goes out.
 */
class FinancingRequestLeadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'SuperAdmin', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        // Conversion creates a funding process: it needs the sector and its
        // entry status (see MidaToolScopingTest for why the ids are pinned).
        \App\Models\BusinessSector::insert([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings'],
        ]);
        $this->seed(ProposalStatusSeeder::class);
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function submit(array $overrides = [])
    {
        return $this->post(route('financiamento.store'), array_merge([
            'requested_capital' => 150000,
            'financing_type' => 'Nova Aquisição',
            'client_name' => 'Visitante do Site',
            'client_email' => 'visitante@exemplo.pt',
            'client_phone' => '912 000 111',
        ], $overrides));
    }

    private function boardLeadIds(User $user): array
    {
        $response = $this->actingAs($user)->get(route('leads.index'));
        $response->assertOk();

        return collect($response->viewData('page')['props']['leads'])->pluck('id')->all();
    }

    // --- The submission ---------------------------------------------------

    public function test_the_financing_form_creates_a_lead_and_no_process(): void
    {
        $this->submit()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(0, Proposal::count());
        $this->assertSame(0, FundingProposal::count());
        $this->assertSame(0, AccountHolder::count());

        $lead = Lead::sole();
        // LF-100249 — public website, no login → Centro de Leads da L&F.
        $this->assertSame('centro_lf', $lead->source);
        $this->assertSame(Lead::CHANNEL_SITE_FINANCING, $lead->capture_channel);
        $this->assertSame('financiamento', $lead->interest);
        $this->assertSame('novo', $lead->status);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertNull($lead->proposal_id);
        $this->assertSame('150000.00', $lead->requested_capital);
        $this->assertSame('Nova Aquisição', $lead->financing_type);
        $this->assertSame('912000111', $lead->phone_normalized);
    }

    public function test_the_visitor_gets_no_rgpd_request(): void
    {
        $this->submit()->assertSessionHasNoErrors();

        $this->assertSame(0, ProposalRgpdConsent::count());
    }

    public function test_management_is_told_and_the_alert_points_to_the_lead(): void
    {
        Notification::fake();
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');

        $this->submit()->assertSessionHasNoErrors();

        $lead = Lead::sole();
        Notification::assertSentTo($ceo, NewFinancingRequestLeadNotification::class,
            fn ($n) => ($n->toArray($ceo)['data']['detail_url'] ?? null) === route('leads.show', $lead->id));
        Notification::assertNotSentTo($consultant, NewFinancingRequestLeadNotification::class);
    }

    public function test_the_alert_email_renders(): void
    {
        $html = view('emails.notifications.new-financing-request-lead', ['data' => [
            'lead_name' => 'Visitante', 'lead_email' => 'v@exemplo.pt', 'lead_phone' => '912000111',
            'requested_capital' => 150000, 'financing_type' => 'Nova Aquisição',
            'marketing_consent' => false, 'detail_url' => 'https://app.example/leads/1',
        ]])->render();

        $this->assertStringContainsString('Novo Pedido de Financiamento', $html);
        $this->assertStringContainsString('150.000,00 €', $html);
        $this->assertStringContainsString('https://app.example/leads/1', $html);
    }

    // --- Visibility: general pool rule (LF-100251) -------------------------

    public function test_everyone_sees_and_can_open_the_unassigned_lead(): void
    {
        $this->submit();
        $lead = Lead::sole();

        foreach (['SuperAdmin', 'CEO', 'CreditManager', 'Coordinator', 'Consultant', 'TeamDirector', 'CreditTeamManager'] as $role) {
            // LF-100640: o Formando já não vê leads reais (TraineeRealDataIsolationTest).
            $user = $this->makeUser($role);
            $this->assertContains($lead->id, $this->boardLeadIds($user), "{$role} should see it");
            $this->actingAs($user)->get(route('leads.show', $lead->id))->assertOk();
        }
    }

    public function test_a_consultant_can_claim_the_unassigned_lead_directly(): void
    {
        $this->submit();
        $lead = Lead::sole();
        $consultant = $this->makeUser('Consultant');

        $this->actingAs($consultant)->post(route('leads.claim', $lead->id))->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    public function test_other_ownerless_site_leads_stay_visible_to_everyone(): void
    {
        // The 26/08 rule (an ownerless lead is visible to every user) still holds
        // for every capture, financing form included since LF-100251.
        $contact = LeadCaptureService::capture([
            'source' => 'centro_lf', 'interest' => 'seguro', 'name' => 'Contacto', 'phone' => '913000000',
        ]);

        $this->assertContains($contact->id, $this->boardLeadIds($this->makeUser('Consultant')));
    }

    public function test_mida_shows_the_unassigned_lead_to_everyone(): void
    {
        $this->submit();
        $lead = Lead::sole();
        $registry = app(MidaToolRegistry::class);

        $ids = fn (User $u) => collect(json_decode($registry->execute('list_leads', [], $u)['content'], true)['leads'] ?? [])
            ->pluck('id')->all();

        $this->assertContains($lead->id, $ids($this->makeUser('Consultant')));
        $this->assertContains($lead->id, $ids($this->makeUser('TeamDirector')));
        $this->assertContains($lead->id, $ids($this->makeUser('CEO')));
    }

    // --- Assign → work → convert ------------------------------------------

    public function test_once_assigned_the_consultant_works_and_converts_it_carrying_the_request(): void
    {
        $manager = $this->makeUser('CreditManager');
        $consultant = $this->makeUser('Consultant');
        $this->submit(['financing_type' => 'Transferência', 'requested_capital' => 98500.5]);
        $lead = Lead::sole();

        $this->actingAs($manager)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();

        $this->assertContains($lead->id, $this->boardLeadIds($consultant));
        $this->actingAs($consultant)->get(route('leads.show', $lead->id))->assertOk();

        // Nothing exists yet: the process is born from the conversion.
        $this->assertSame(0, Proposal::count());
        $this->actingAs($consultant)->post(route('leads.convert', $lead->id))->assertRedirect();

        $lead->refresh();
        $this->assertNotNull($lead->proposal_id);
        $funding = FundingProposal::where('proposal_id', $lead->proposal_id)->sole();
        $this->assertEquals(98500.5, (float) $funding->requested_capital);
        $this->assertSame('Transferência', $funding->financing_type);
        // Conversion is where the RGPD request belongs.
        $this->assertSame(1, ProposalRgpdConsent::where('proposal_id', $lead->proposal_id)->count());
    }

    // --- GC on conversion (option A, 17/09) ----------------------------------

    /** Assign the unassigned site lead to $consultant and convert it as them. */
    private function convertAs(User $consultant, User $manager): Proposal
    {
        $lead = Lead::latest('id')->first();
        $this->actingAs($manager)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($consultant)->post(route('leads.convert', $lead->id))->assertRedirect();

        return Proposal::findOrFail($lead->fresh()->proposal_id);
    }

    public function test_without_a_default_gc_the_converted_site_lead_goes_to_the_super_gc(): void
    {
        $superGc = $this->makeUser('CreditManager');
        $consultant = $this->makeUser('Consultant');
        $this->submit();

        $proposal = $this->convertAs($consultant, $superGc);

        $this->assertSame($superGc->id, (int) $proposal->credit_manager_id);
        $this->assertTrue(\App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', '%atribuição automática (lead do formulário público do website)%')
            ->exists());
    }

    public function test_the_consultants_default_gc_wins_over_the_super_gc(): void
    {
        $superGc = $this->makeUser('CreditManager');
        $gc = $this->makeUser('CreditTeamManager');
        $consultant = $this->makeUser('Consultant');
        $consultant->forceFill(['default_credit_manager_id' => $gc->id])->save();
        $this->submit();

        $proposal = $this->convertAs($consultant, $superGc);

        $this->assertSame($gc->id, (int) $proposal->credit_manager_id);
    }

    public function test_with_no_single_super_gc_the_process_waits_in_por_atribuir(): void
    {
        $superGc = $this->makeUser('CreditManager');
        $this->makeUser('CreditManager');
        $consultant = $this->makeUser('Consultant');
        $this->submit();

        $proposal = $this->convertAs($consultant, $superGc);

        $this->assertNull($proposal->credit_manager_id);
    }

    public function test_leads_from_other_origins_keep_the_por_atribuir_rule(): void
    {
        $this->makeUser('CreditManager');
        $consultant = $this->makeUser('Consultant');
        $lead = Lead::create([
            'source' => 'pessoal', 'name' => 'Cliente próprio', 'phone' => '914000000',
            'interest' => 'financiamento', 'status' => 'novo', 'owner_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)->post(route('leads.convert', $lead->id))->assertRedirect();

        $this->assertNull(Proposal::findOrFail($lead->fresh()->proposal_id)->credit_manager_id);
    }

    // --- Returning visitor ---------------------------------------------------

    public function test_a_second_request_while_the_lead_is_open_updates_the_same_lead(): void
    {
        $this->submit();
        $this->submit(['client_phone' => '+351912000111', 'requested_capital' => 200000, 'financing_type' => 'Transferência']);

        $lead = Lead::sole();
        $this->assertSame('200000.00', $lead->requested_capital);
        $this->assertSame('Transferência', $lead->financing_type);
        $this->assertSame(0, Proposal::count());
    }

    public function test_a_repeat_request_refreshes_the_automatic_note_the_process_inherits(): void
    {
        $manager = $this->makeUser('CreditManager');
        $consultant = $this->makeUser('Consultant');
        $this->submit(['requested_capital' => 150000, 'financing_type' => 'Nova Aquisição']);
        $this->submit(['requested_capital' => 200000, 'financing_type' => 'Transferência']);

        $proposal = $this->convertAs($consultant, $manager);

        $notes = FundingProposal::where('proposal_id', $proposal->id)->sole()->notes;
        $this->assertStringContainsString('Transferência · 200 000,00 €', $notes);
        $this->assertStringNotContainsString('150 000,00', $notes);
    }

    public function test_a_repeat_request_keeps_a_note_written_by_hand(): void
    {
        $this->submit();
        Lead::sole()->update(['notes' => 'Cliente prefere contacto à tarde.']);

        $this->submit(['requested_capital' => 200000, 'financing_type' => 'Transferência']);

        $lead = Lead::sole();
        $this->assertSame('Cliente prefere contacto à tarde.', $lead->notes);
        $this->assertSame('200000.00', $lead->requested_capital);
    }

    public function test_a_repeat_request_on_an_assigned_lead_tells_the_assignee_and_not_por_atribuir(): void
    {
        $ceo = $this->makeUser('CEO');
        $manager = $this->makeUser('CreditManager');
        $consultant = $this->makeUser('Consultant');
        $this->submit(['requested_capital' => 120000]);
        $lead = Lead::sole();
        $this->actingAs($manager)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();
        auth()->logout();

        Notification::fake();
        $this->submit(['requested_capital' => 150000, 'financing_type' => 'Transferência'])->assertSessionHasNoErrors();

        $this->assertSame('150000.00', $lead->fresh()->requested_capital);
        Notification::assertSentTo($consultant, NewFinancingRequestLeadNotification::class,
            fn ($n) => ($n->toArray($consultant)['data']['assigned_name'] ?? null) === $consultant->name);
        // Management still hears about it, once each, as a repeat on an assigned lead.
        Notification::assertSentToTimes($ceo, NewFinancingRequestLeadNotification::class, 1);
        Notification::assertSentTo($ceo, NewFinancingRequestLeadNotification::class,
            fn ($n) => str_starts_with($n->toArray($ceo)['title'], 'Pedido de Financiamento Repetido'));

        $html = view('emails.notifications.new-financing-request-lead', ['data' => [
            'lead_name' => 'Visitante', 'requested_capital' => 150000, 'assigned_name' => $consultant->name,
        ]])->render();
        $this->assertStringNotContainsString('por atribuir', $html);
        $this->assertStringContainsString('já está atribuída a ' . e($consultant->name), $html);
    }

    public function test_a_repeat_request_on_an_unassigned_lead_keeps_the_por_atribuir_alert(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->submit();

        Notification::fake();
        $this->submit(['requested_capital' => 200000]);

        Notification::assertNotSentTo($consultant, NewFinancingRequestLeadNotification::class);
        $html = view('emails.notifications.new-financing-request-lead', ['data' => ['lead_name' => 'Visitante']])->render();
        $this->assertStringContainsString('por atribuir', $html);
    }

    public function test_a_request_after_the_lead_was_closed_opens_a_new_lead(): void
    {
        $this->submit();
        Lead::sole()->update(['status' => 'perdido']);

        $this->submit();

        $this->assertSame(2, Lead::count());
        $this->assertSame('novo', Lead::latest('id')->first()->status);
    }

    public function test_a_request_after_the_lead_was_converted_opens_a_new_lead(): void
    {
        $manager = $this->makeUser('CreditManager');
        $this->submit();
        $first = Lead::sole();
        $this->actingAs($manager)->post(route('leads.convert', $first->id))->assertRedirect();
        $this->assertNotNull($first->fresh()->proposal_id);

        $this->submit(['requested_capital' => 30000, 'financing_type' => 'Crédito Pessoal']);

        $this->assertSame(2, Lead::count());
        $this->assertSame('150000.00', $first->fresh()->requested_capital);
        $new = Lead::latest('id')->first();
        $this->assertNull($new->proposal_id);
        $this->assertSame('Crédito Pessoal', $new->financing_type);
    }

    public function test_a_large_amount_is_stored_like_the_process_column_allows(): void
    {
        $this->submit(['requested_capital' => 10000000000])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('10000000000.00', Lead::sole()->requested_capital);
    }

    public function test_a_request_never_lands_on_a_consultants_personal_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $personal = Lead::create([
            'source' => 'pessoal', 'name' => 'Cliente do consultor', 'phone' => '912000111',
            'interest' => 'seguro', 'status' => 'contactado', 'owner_id' => $consultant->id,
        ]);

        $this->submit();

        $this->assertSame(2, Lead::count());
        $this->assertNull($personal->fresh()->requested_capital);
        $this->assertSame(Lead::CHANNEL_SITE_FINANCING, Lead::latest('id')->first()->capture_channel);
    }
}
