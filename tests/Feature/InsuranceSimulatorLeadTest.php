<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use App\Notifications\LeadWantsContactNotification;
use App\Notifications\NewLeadCreatedNotification;
use App\Services\LeadCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100249 — a public insurance simulation feeds the Lead Centre.
 *
 * Client report: an insurance simulation submitted on the site created no lead;
 * only the credit simulator and the financing form did. Every public insurance
 * simulator (Vida Pleno, Vida Habitação, Saúde, Saúde RVS, Acidentes Pessoais)
 * now creates — or, for a returning visitor, updates — a lead in the Lead
 * Centre pool, visible to every user like any other unowned lead (LF-100251,
 * general pool rule), linked to its simulation(s).
 */
class InsuranceSimulatorLeadTest extends TestCase
{
    private const VH_SOAP_OK = '<?xml version="1.0" encoding="utf-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
        . '<ObterResultadosSimulacaoRVHObjJsonResponse xmlns="http://tempuri.org/">'
        . '<ObterResultadosSimulacaoRVHObjJsonResult>'
        . '<Sucesso>true</Sucesso><PremioTotalAnual>123.45</PremioTotalAnual><PremioTotalFracionado>10.29</PremioTotalFracionado>'
        . '</ObterResultadosSimulacaoRVHObjJsonResult>'
        . '</ObterResultadosSimulacaoRVHObjJsonResponse></soap:Body></soap:Envelope>';

    use RefreshDatabase;

    private const EMAIL = 'visitante.seguro@exemplo.pt';
    private const PHONE = '912 345 678';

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

        // Real Vida is never called: authentication and every quote are faked.
        // The VH quote is SOAP: since LF-1153 an answer the XML parser cannot
        // read is a failure (503), not a quote, so it gets a real envelope.
        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*apiSimuladorRH*' => Http::response(self::VH_SOAP_OK, 200, ['Content-Type' => 'text/xml']),
            '*' => Http::response([
                'sucesso' => true,
                'premioTotalAnual' => 123.45,
                'premiumTotal' => 123.45,
            ], 200),
        ]);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function contact(array $overrides = []): array
    {
        return array_merge(['email' => self::EMAIL, 'phone' => self::PHONE], $overrides);
    }

    private function simulateVp(array $overrides = [])
    {
        return $this->postJson(route('simulate-vp-public'), array_merge([
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1980-05-01',
            'capital' => 150000,
            'deadLine' => 30,
        ], $this->contact($overrides)));
    }

    private function boardLeadIds(User $user): array
    {
        $response = $this->actingAs($user)->get(route('leads.index'));
        $response->assertOk();

        return collect($response->viewData('page')['props']['leads'])->pluck('id')->all();
    }

    // --- The submission ---------------------------------------------------

    public function test_a_public_vp_simulation_creates_a_lead_linked_to_the_simulation(): void
    {
        $this->simulateVp()->assertOk()->assertJson(['success' => true]);

        $simulation = Simulation::sole();
        $lead = Lead::sole();

        $this->assertSame($lead->id, (int) $simulation->lead_id);
        // Public website, no login → Centro de Leads da L&F, never «Microsite».
        $this->assertSame('centro_lf', $lead->source);
        $this->assertSame(Lead::CHANNEL_SITE_INSURANCE_SIMULATOR, $lead->capture_channel);
        $this->assertSame('seguro', $lead->interest);
        $this->assertSame('novo', $lead->status);
        $this->assertSame(self::EMAIL, $lead->email);
        $this->assertSame('912345678', $lead->phone_normalized);
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertStringContainsString('Vida Pleno', (string) $lead->notes);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicInsuranceSimulators')]
    public function test_every_public_insurance_simulator_creates_a_lead(string $route, string $type, array $payload): void
    {
        $this->postJson(route($route), array_merge($payload, $this->contact()))->assertOk();

        $simulation = Simulation::sole();
        $this->assertSame($type, $simulation->simulation_type);
        $this->assertTrue((bool) $simulation->is_public);

        $lead = Lead::sole();
        $this->assertSame($lead->id, (int) $simulation->lead_id);
        $this->assertSame(Lead::CHANNEL_SITE_INSURANCE_SIMULATOR, $lead->capture_channel);
        $this->assertSame('seguro', $lead->interest);
    }

    public static function publicInsuranceSimulators(): array
    {
        return [
            'Vida Pleno' => ['simulate-vp-public', 'vp', [
                'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            ]],
            'Vida Habitação' => ['simulate-vh-public', 'vh', [
                'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            ]],
            'Saúde' => ['simulate-health-public', 'health', [
                'birthDate' => '1980-05-01', 'policyHolderAge' => 46, 'amount' => 25000,
            ]],
            'Saúde RVS' => ['simulate-health-rvs-public', 'health', [
                'birthDate' => '1980-05-01', 'policyHolderAge' => 46, 'amount' => 25000,
            ]],
            'Acidentes Pessoais' => ['simulate-personal-accidents-public', 'personal-accidents', [
                'birthday' => '1980-05-01', 'professionCode' => 42, 'payment' => 65, 'version' => 29,
            ]],
        ];
    }

    public function test_a_staff_simulation_creates_no_lead(): void
    {
        $staff = $this->makeUser('CEO');
        $staff->forceFill(['can_access_insurance' => true])->save();

        $this->actingAs($staff)
            ->postJson(route('simulate-vp'), [
                'numberOfInsurances' => 1, 'birthDay1Insurance' => '1980-05-01', 'capital' => 150000, 'deadLine' => 30,
            ])
            ->assertOk();

        $this->assertSame(1, Simulation::count());
        $this->assertSame(0, Lead::count());
    }

    // --- Returning visitor: one person, one lead ---------------------------

    public function test_a_repeat_simulation_by_the_same_person_updates_the_same_lead(): void
    {
        $this->simulateVp()->assertOk();
        // Same phone written differently, email in another case.
        $this->simulateVp(['email' => 'Visitante.Seguro@Exemplo.pt', 'phone' => '+351 912345678'])->assertOk();

        $lead = Lead::sole();
        $this->assertSame(2, Simulation::where('lead_id', $lead->id)->count());
        $this->assertTrue(
            $lead->activities()->where('event', 'note')->where('note', 'like', '%Simulação de seguro no site: Vida Pleno%')->exists(),
            'The repeat simulation must be a timeline note on the existing lead.'
        );
    }

    public function test_a_consultants_own_lead_with_the_same_contact_is_never_touched(): void
    {
        $consultant = $this->makeUser('Consultant');
        $personal = Lead::create([
            'source' => 'pessoal', 'name' => 'Cliente do Rui', 'email' => self::EMAIL,
            'interest' => 'seguro', 'status' => 'contactado', 'owner_id' => $consultant->id,
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->simulateVp()->assertOk();

        $this->assertSame(2, Lead::count());
        $this->assertSame(0, $personal->activities()->count());
        $this->assertSame('contactado', $personal->fresh()->status);
        $this->assertNotSame($personal->id, (int) Simulation::sole()->lead_id);
    }

    private function submitContactForm(): void
    {
        config(['mail.contact.contact' => 'geral@lfimovida.pt', 'mail.default' => 'array']);

        $this->post(route('contact.store'), [
            'name' => 'Ana Silva', 'phone' => self::PHONE, 'email' => self::EMAIL,
            'message' => 'Gostaria de mais informações.',
        ])->assertSessionHasNoErrors();
    }

    public function test_one_person_keeps_one_lead_across_every_public_site_entry(): void
    {
        config(['mail.contact.contact' => 'geral@lfimovida.pt', 'mail.default' => 'array']);
        $this->post(route('contact.store'), [
            'name' => 'Ana Silva', 'phone' => self::PHONE, 'email' => self::EMAIL,
            'message' => 'Gostaria de mais informações.',
        ])->assertSessionHasNoErrors();
        $contactLead = Lead::sole();

        $this->simulateVp()->assertOk();
        $this->post(route('financiamento.store'), [
            'requested_capital' => 150000,
            'financing_type' => 'Nova Aquisição',
            'client_name' => 'Ana Silva',
            'client_email' => self::EMAIL,
            'client_phone' => '+351 912345678',
        ])->assertSessionHasNoErrors();

        $lead = Lead::sole();
        $this->assertSame($contactLead->id, $lead->id);
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);
        $this->assertSame(2, $lead->activities()->where('note', 'like', 'Novo contacto via%')->count());
        $this->assertContains($lead->id, $this->boardLeadIds($this->makeUser('Consultant')));
        $this->assertSame('150000.00', number_format((float) $lead->requested_capital, 2, '.', ''));
    }

    public function test_a_financing_request_reusing_a_simulator_lead_takes_over_its_interest_and_channel(): void
    {
        $this->simulateVp()->assertOk();
        $simulatorLead = Lead::sole();
        $this->assertSame('seguro', $simulatorLead->interest);
        $this->assertSame(Lead::CHANNEL_SITE_INSURANCE_SIMULATOR, $simulatorLead->capture_channel);

        $this->post(route('financiamento.store'), [
            'requested_capital' => 150000,
            'financing_type' => 'Nova Aquisição',
            'client_name' => 'Ana Silva',
            'client_email' => self::EMAIL,
            'client_phone' => self::PHONE,
        ])->assertSessionHasNoErrors();

        $lead = Lead::sole();
        // Same lead, not a new one — the cross-entry dedupe still holds.
        $this->assertSame($simulatorLead->id, $lead->id);
        // LF-100249 fix — the financing request's own identity takes over, not
        // just its capital/type fields, so the lead converts into a credit
        // process and picks up the website GC rule instead of staying stuck on
        // the simulator's "seguro" / simulator channel.
        $this->assertSame('financiamento', $lead->interest);
        $this->assertSame(Lead::CHANNEL_SITE_FINANCING, $lead->capture_channel);
        $this->assertSame('150000.00', number_format((float) $lead->requested_capital, 2, '.', ''));
        $this->assertStringStartsWith(LeadCaptureService::FINANCING_NOTE_PREFIX, $lead->notes);
    }

    public function test_a_later_entry_with_a_name_names_the_simulator_lead(): void
    {
        $this->simulateVp()->assertOk();
        $this->assertSame('Sem nome', Lead::sole()->name);

        $this->post(route('financiamento.store'), [
            'requested_capital' => 150000,
            'financing_type' => 'Nova Aquisição',
            'client_name' => 'Ana Silva',
            'client_email' => self::EMAIL,
            'client_phone' => self::PHONE,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Ana Silva', Lead::sole()->name);
    }

    public function test_a_simulation_on_an_assigned_contact_form_lead_keeps_it_with_the_assignee(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->submitContactForm();
        $lead = $this->assignSoleLeadTo($consultant);

        Notification::fake();
        $this->simulateVp()->assertOk();

        $this->assertSame(1, Lead::count());
        $this->assertNull($lead->fresh()->capture_channel);
        $this->assertSame($lead->id, (int) Simulation::sole()->lead_id);
        Notification::assertSentTo($consultant, NewLeadCreatedNotification::class, fn ($n) => true);
    }

    public function test_a_simulation_after_the_site_lead_was_closed_opens_a_new_lead(): void
    {
        $this->submitContactForm();
        Lead::sole()->update(['status' => 'perdido']);

        $this->simulateVp()->assertOk();

        $this->assertSame(2, Lead::count());
        $this->assertNotSame(Lead::oldest('id')->first()->id, (int) Simulation::sole()->lead_id);
    }

    public function test_asking_to_be_contacted_is_noted_on_the_lead(): void
    {
        $token = $this->simulateVp()->assertOk()->json('simulation_token');

        $this->postJson(route('simulations.update-contact', $token), ['wants_contact' => true])->assertOk();

        $this->assertTrue(
            Lead::sole()->activities()->where('note', 'like', 'Pediu para ser contactado%Vida Pleno%')->exists()
        );
    }

    private function assignSoleLeadTo(User $consultant): Lead
    {
        $lead = Lead::sole();
        $this->actingAs($this->makeUser('CEO'))
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();
        auth()->logout();

        return $lead;
    }

    public function test_a_repeat_simulation_on_an_assigned_lead_tells_the_assignee(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->simulateVp()->assertOk();
        $this->assignSoleLeadTo($consultant);

        Notification::fake();
        $this->simulateVp()->assertOk();

        Notification::assertSentTo($consultant, NewLeadCreatedNotification::class, fn ($n) => true);
        $this->assertSame(1, Lead::count());
    }

    public function test_a_contact_request_on_an_assigned_lead_tells_the_assignee(): void
    {
        $consultant = $this->makeUser('Consultant');
        $token = $this->simulateVp()->assertOk()->json('simulation_token');
        $this->assignSoleLeadTo($consultant);

        Notification::fake();
        $this->postJson(route('simulations.update-contact', $token), ['wants_contact' => true])->assertOk();

        Notification::assertSentTo($consultant, LeadWantsContactNotification::class, fn ($n) => true);
    }

    // --- Visibility: general pool rule (LF-100251) -------------------------

    public function test_everyone_sees_the_unassigned_lead(): void
    {
        $this->simulateVp()->assertOk();
        $lead = Lead::sole();

        foreach (['CEO', 'MarketingDirector', 'OperationsDirector', 'Consultant', 'TeamDirector', 'Trainee'] as $role) {
            $user = $this->makeUser($role);
            $this->assertContains($lead->id, $this->boardLeadIds($user), "{$role} should see it");
            $this->actingAs($user)->get(route('leads.show', $lead->id))->assertOk();

            $counts = collect($this->actingAs($user)->get(route('leads.index'))->viewData('page')['props']['origins'])
                ->pluck('count', 'id');
            $this->assertSame(1, $counts['centro_lf'], "{$role}: counted under «Centro de Leads da L&F»");
            $this->assertSame(0, $counts['microsite'], "{$role}: never under «Leads da Microsite»");
        }
    }

    public function test_a_consultant_can_claim_the_unassigned_lead_directly(): void
    {
        $this->simulateVp()->assertOk();
        $lead = Lead::sole();
        $consultant = $this->makeUser('Consultant');

        $this->actingAs($consultant)->post(route('leads.claim', $lead->id))->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    public function test_once_assigned_the_consultant_sees_it(): void
    {
        $manager = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $this->simulateVp()->assertOk();
        $lead = Lead::sole();

        $this->actingAs($manager)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertSessionHasNoErrors();

        $this->assertContains($lead->id, $this->boardLeadIds($consultant));
        $this->actingAs($consultant)->get(route('leads.show', $lead->id))->assertOk();
    }

    public function test_other_site_leads_stay_visible_to_everyone(): void
    {
        $contact = LeadCaptureService::capture([
            'source' => 'centro_lf', 'interest' => 'seguro', 'name' => 'Contacto', 'phone' => '913000000',
        ]);

        $this->assertContains($contact->id, $this->boardLeadIds($this->makeUser('Consultant')));
    }

    // --- Origin: the public website is the Lead Centre (Ricardo, 17/09) -----

    public function test_the_public_contact_form_lead_is_a_lead_centre_lead(): void
    {
        config(['mail.contact.contact' => 'geral@lfimovida.pt', 'mail.default' => 'array']);

        $this->post(route('contact.store'), [
            'name' => 'Ana Silva', 'phone' => '912345678', 'email' => 'ana.silva@example.com',
            'message' => 'Gostaria de mais informações.',
        ])->assertSessionHasNoErrors();

        $lead = Lead::sole();
        $this->assertSame('centro_lf', $lead->source);
        $this->assertSame('centro_lf', $lead->origin());
    }

    public function test_existing_ownerless_site_leads_move_to_the_lead_centre_and_agent_microsite_leads_stay(): void
    {
        $agent = $this->makeUser('Consultant');
        $site = Lead::create(['source' => 'microsite', 'name' => 'Do site', 'phone' => '930000001', 'interest' => 'seguro', 'status' => 'novo']);
        $legacy = Lead::create(['source' => 'site_simulador', 'name' => 'Antiga', 'phone' => '930000002', 'interest' => 'seguro', 'status' => 'novo']);
        $agentMicrosite = Lead::create([
            'source' => 'microsite', 'name' => 'Do microsite', 'phone' => '930000003', 'interest' => 'seguro',
            'status' => 'novo', 'owner_id' => $agent->id, 'assigned_consultant_id' => $agent->id,
        ]);
        $manualCentre = Lead::create([
            'source' => 'centro_lf', 'name' => 'Manual', 'phone' => '930000004', 'interest' => 'seguro',
            'status' => 'novo', 'owner_id' => $agent->id, 'created_by_id' => $agent->id,
        ]);

        $migration = require database_path('migrations/2026_09_17_120000_move_public_site_leads_to_lead_centre_source.php');
        $migration->up();

        $this->assertSame('centro_lf', $site->fresh()->source);
        $this->assertSame('centro_lf', $legacy->fresh()->source);
        $this->assertSame('microsite', $agentMicrosite->fresh()->source);

        $migration->down();

        $this->assertSame('microsite', $site->fresh()->source);
        $this->assertSame('microsite', $agentMicrosite->fresh()->source);
        $this->assertSame('centro_lf', $manualCentre->fresh()->source);
    }

    // --- Readers ------------------------------------------------------------

    public function test_the_lead_detail_lists_its_simulations(): void
    {
        $this->simulateVp()->assertOk();
        $lead = Lead::sole();

        $props = $this->actingAs($this->makeUser('CEO'))
            ->get(route('leads.show', $lead->id))
            ->assertOk()
            ->viewData('page')['props']['lead'];

        $this->assertCount(1, $props['simulations']);
        $this->assertSame('vp', $props['simulations'][0]['simulation_type']);
        $this->assertSame(Simulation::sole()->id, $props['simulations'][0]['id']);
        $this->assertArrayNotHasKey('public_token', $props['simulations'][0]);
        $this->assertArrayNotHasKey('form_data', $props['simulations'][0]);
    }

    public function test_the_simulation_link_is_only_offered_to_who_can_open_it(): void
    {
        $this->simulateVp()->assertOk();
        $lead = Lead::sole();

        $simulationsFor = fn (User $u) => $this->actingAs($u)->get(route('leads.show', $lead->id))
            ->assertOk()->viewData('page')['props']['lead']['simulations'];

        $withInsurance = $this->makeUser('CEO');
        $withInsurance->forceFill(['can_access_insurance' => true])->save();
        $this->assertTrue($simulationsFor($withInsurance)[0]['can_view']);
        $this->actingAs($withInsurance)->get(route('simulation.view', Simulation::sole()->id))->assertOk();

        $creditOnly = $this->makeUser('CreditManager');
        $creditOnly->forceFill(['can_access_insurance' => false])->save();
        $this->assertFalse($simulationsFor($creditOnly)[0]['can_view']);
    }

    public function test_the_new_lead_email_links_to_the_lead(): void
    {
        $html = view('emails.notifications.new-lead-created', ['data' => [
            'simulation_type' => 'vp', 'email' => self::EMAIL, 'phone' => self::PHONE,
            'premium_total' => 123.45, 'capital' => 100000,
            'detail_url' => 'https://app.example/leads/7',
        ]])->render();

        $this->assertStringContainsString('https://app.example/leads/7', $html);
        $this->assertStringContainsString('Ver Lead', $html);
    }

    public function test_deleting_the_lead_keeps_the_simulation(): void
    {
        $this->simulateVp()->assertOk();

        Lead::sole()->delete();

        $this->assertNull(Simulation::sole()->lead_id);
    }
}
