<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FamilyRelationship;
use App\Models\GeneralSetting;
use App\Models\Gender;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\PaymentSplitting;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100312 — «Converter em proposta» numa lead de seguro.
 *
 * Antes: a lead passava a «proposta» e o utilizador ia parar ao /simular
 * genérico com um flash `lead_prefill` que nada lia; a lead nunca ficava
 * ligada à proposta. Agora a conversão abre o assistente de emissão de seguros
 * com o tipo de seguro (quando a lead o diz) e os contactos da lead, e a
 * submissão liga a lead à proposta emitida.
 */
class LeadInsuranceConversionTest extends TestCase
{
    use RefreshDatabase;

    private const FULL_LIFE = 4;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'CreditManager', 'Trainee'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        // Ids explícitos: o assistente identifica o produto pelo id (1..4) e o
        // AUTO_INCREMENT do MariaDB deriva ao longo da suite.
        foreach ([[1, 'Seguros', 'insurances'], [2, 'Financiamentos', 'fundings']] as [$id, $name, $slug]) {
            if (! BusinessSector::find($id)) {
                $sector = new BusinessSector();
                $sector->id = $id;
                $sector->name = $name;
                $sector->slug = $slug;
                $sector->save();
            }
        }
        foreach ([
            [1, 'Seguro de Saúde e Hospitalização', 'health-hospitalization', '91'],
            [2, 'Seguro de Vida Habitação', 'home-life', '07'],
            [3, 'Seguro de Acidentes Pessoais Global', 'personal-accidents', '93'],
            [4, 'Seguro de Vida Pleno', 'full-life', '08'],
        ] as [$id, $name, $slug, $rvCode]) {
            if (! InsuranceType::find($id)) {
                $type = new InsuranceType();
                $type->id = $id;
                $type->business_sector_id = 1;
                $type->name = $name;
                $type->slug = $slug;
                $type->rv_code = $rvCode;
                $type->save();
            }
        }
    }

    private function consultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    private function insuranceLead(User $owner, array $extra = []): Lead
    {
        return Lead::create(array_merge([
            'source' => 'pessoal', 'name' => 'Carla Teste', 'phone' => '912345678',
            'email' => 'carla@example.com', 'interest' => 'seguro', 'status' => 'novo',
            'owner_id' => $owner->id, 'assigned_consultant_id' => $owner->id,
        ], $extra));
    }

    private function simulation(Lead $lead, string $type): void
    {
        Simulation::create([
            'simulation_type' => $type,
            'is_public' => true,
            'form_data' => [],
            'lead_id' => $lead->id,
        ]);
    }

    public function test_a_simulator_lead_opens_the_wizard_on_its_product_with_its_contacts(): void
    {
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant, ['source' => 'centro_lf', 'capture_channel' => Lead::CHANNEL_SITE_INSURANCE_SIMULATOR]);
        $this->simulation($lead, 'vp');

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertRedirect(route('proposal.policyholder-question'));

        $proposal = session('proposal');
        $this->assertSame(1, $proposal['steps']['proposal.business-sector']['business_sector']);
        $this->assertSame(self::FULL_LIFE, (int) $proposal['steps']['proposal.insurance-type']['insurance']);
        $this->assertSame($lead->id, $proposal['lead_id']);
        $this->assertSame($consultant->id, $proposal['creator_id']);
        $this->assertSame(
            ['name' => 'Carla Teste', 'email' => 'carla@example.com', 'phone_number' => '+351912345678'],
            $proposal['lead_prefill']
        );

        $lead->refresh();
        $this->assertSame('proposta', $lead->status);
        $this->assertNull($lead->proposal_id, 'the insurance proposal only exists once the wizard is submitted');
        $this->assertSame(1, $lead->activities()->where('event', 'converted')->count());

        // Re-clicking reopens the wizard without a second timeline entry.
        $this->actingAs($consultant)->post(route('leads.convert', $lead->id))->assertRedirect(route('proposal.policyholder-question'));
        $this->assertSame(1, $lead->activities()->where('event', 'converted')->count());
    }

    public function test_a_microsite_lead_takes_its_product_from_the_card_it_came_from(): void
    {
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant, ['source' => 'microsite', 'notes' => "Produto: Seguro Saúde\nLigar à tarde."]);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertRedirect(route('proposal.policyholder-question'));

        $this->assertSame(1, (int) session('proposal')['steps']['proposal.insurance-type']['insurance']);
    }

    public function test_a_lead_without_a_product_starts_on_the_insurance_type_and_skips_the_placeholder_name(): void
    {
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant, ['name' => Lead::PLACEHOLDER_NAME, 'email' => null]);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertRedirect(route('proposal.insurance-type'));

        $proposal = session('proposal');
        $this->assertArrayNotHasKey('proposal.insurance-type', $proposal['steps']);
        $this->assertSame(['phone_number' => '+351912345678'], $proposal['lead_prefill']);

        // The type step renders from the seeded session.
        $this->actingAs($consultant)->get(route('proposal.insurance-type'))->assertOk();
    }

    public function test_the_policyholder_form_is_prefilled_but_a_saved_step_wins(): void
    {
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant);
        $this->simulation($lead, 'vp');

        $this->actingAs($consultant)->post(route('leads.convert', $lead->id));
        $this->get(route('proposal.policyholder-question'))->assertOk();
        $this->post(route('proposal.policyholder-question-post'), ['is_first_insured' => false])
            ->assertRedirect(route('proposal.policyholder'));

        $this->get(route('proposal.policyholder'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Proposal/Insurances/PersonForm')
                ->where('stepData.name', 'Carla Teste')
                ->where('stepData.email', 'carla@example.com'));

        $saved = session('proposal');
        $saved['steps']['proposal.policyholder'] = ['name' => 'Outro Nome'];
        session()->put('proposal', $saved);

        $this->get(route('proposal.policyholder'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('stepData.name', 'Outro Nome'));
    }

    public function test_a_credit_only_account_is_refused_before_the_lead_moves(): void
    {
        $consultant = $this->consultant();
        $consultant->forceFill(['can_access_insurance' => false])->save();
        $lead = $this->insuranceLead($consultant);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertSessionHasErrors('convert');

        $this->assertSame('novo', $lead->fresh()->status);
        $this->assertFalse(session()->has('proposal'));
    }

    public function test_another_structures_lead_is_still_refused(): void
    {
        $owner = $this->consultant();
        $lead = $this->insuranceLead($owner);

        $this->actingAs($this->consultant())
            ->post(route('leads.convert', $lead->id))
            ->assertForbidden();

        $this->assertSame('novo', $lead->fresh()->status);
    }

    public function test_an_already_linked_insurance_lead_reopens_its_proposal_review(): void
    {
        $consultant = $this->consultant();
        $proposal = new Proposal();
        $proposal->business_sector_id = 1;
        $proposal->creator_id = $consultant->id;
        $proposal->proposal_status_id = $this->insuranceStatus()->id;
        $proposal->save();
        $lead = $this->insuranceLead($consultant, ['status' => 'proposta', 'proposal_id' => $proposal->id]);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertRedirect(route('proposal.review-insurance-specific', $proposal->id));
    }

    // --- link-back on submission -----------------------------------------

    private function readyToSubmit(): void
    {
        GeneralSetting::updateOrCreate(['key' => 'cc_upload_mandatory'], ['value' => '0', 'type' => 'boolean']);
        $this->insuranceStatus();
    }

    private function insuranceStatus(): ProposalStatus
    {
        return ProposalStatus::where('business_sector_id', 1)->where('slug', 'insurance-pending-validation')->first()
            ?? tap(new ProposalStatus(), function (ProposalStatus $status) {
                $status->name = 'Pendente de Validação';
                $status->slug = 'insurance-pending-validation';
                $status->business_sector_id = 1;
                $status->save();
            });
    }

    private function completeFullLifeSteps(): void
    {
        $gender = Gender::first() ?? tap((new Gender())->forceFill(['name' => 'Feminino']))->save();
        if (! FamilyRelationship::find(1)) {
            $relationship = new FamilyRelationship();
            $relationship->forceFill(['id' => 1, 'name' => 'Próprio', 'rv_code' => 1])->save();
        }
        $splitting = PaymentSplitting::first() ?? tap((new PaymentSplitting())->forceFill(['name' => 'Mensal', 'order' => 1]))->save();

        $proposal = session('proposal');
        $proposal['steps']['proposal.policyholder-question'] = ['is_first_insured' => true];
        $proposal['steps']['proposal.first-insured-person'] = [
            'name' => 'Carla Teste', 'taxpayer_number' => '123456789', 'email' => 'carla@example.com',
            'phone_number' => '912345678', 'address' => 'Rua A, 1', 'zip_code' => '1000-001',
            'citizen_card' => '12345678', 'citizen_card_expiration' => '2030-01-01', 'birth_date' => '1990-01-01',
            'place_of_birth' => 'Lisboa', 'citizenship' => 'Portuguesa', 'gender' => $gender->id,
            'marital_status' => 'Solteiro', 'profession' => 'Engenheira', 'weight' => '60', 'height' => '165',
            'health_issues' => 'Nenhum',
        ];
        $proposal['steps']['proposal.full-life-insurance-step-1'] = [
            'insured_amount' => '50000', 'selected_coverages' => [], 'iban' => 'PT50000201231234567890154',
            'payment_splitting' => $splitting->id, 'start_date' => now()->addMonth()->toDateString(),
        ];
        session()->put('proposal', $proposal);
    }

    public function test_submitting_the_wizard_links_the_lead_to_the_emitted_proposal(): void
    {
        $this->readyToSubmit();
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant);
        $this->simulation($lead, 'vp');

        $this->actingAs($consultant)->post(route('leads.convert', $lead->id));
        $this->completeFullLifeSteps();

        $this->post(route('proposal.insurance-submit'))->assertSessionHasNoErrors();

        $proposal = Proposal::sole();
        $this->assertSame(1, (int) $proposal->business_sector_id);
        $lead->refresh();
        $this->assertSame($proposal->id, (int) $lead->proposal_id);
        $this->assertSame('proposta', $lead->status);
        $this->assertTrue($lead->activities()->where('event', 'converted')->get()
            ->contains(fn ($activity) => (int) ($activity->meta['proposal_id'] ?? 0) === $proposal->id));
    }

    public function test_a_lead_id_planted_in_a_draft_does_not_link_someone_elses_lead(): void
    {
        $this->readyToSubmit();
        $owner = $this->consultant();
        $foreignLead = $this->insuranceLead($owner);

        // Another consultant converts one of their own leads, then edits the
        // session (as a restored browser draft could) to point at a lead they
        // never converted.
        $consultant = $this->consultant();
        $ownLead = $this->insuranceLead($consultant, ['phone' => '913333333']);
        $this->simulation($ownLead, 'vp');
        $this->actingAs($consultant)->post(route('leads.convert', $ownLead->id));
        $this->completeFullLifeSteps();
        $planted = session('proposal');
        $planted['lead_id'] = $foreignLead->id;
        session()->put('proposal', $planted);

        $this->post(route('proposal.insurance-submit'))->assertSessionHasNoErrors();

        $this->assertSame(1, Proposal::count(), 'the proposal itself is still emitted');
        $this->assertNull($foreignLead->fresh()->proposal_id);
        $this->assertNull($ownLead->fresh()->proposal_id);
    }

    public function test_an_abandoned_conversion_does_not_follow_the_next_proposal_from_the_homepage(): void
    {
        $this->readyToSubmit();
        $consultant = $this->consultant();
        $leadX = $this->insuranceLead($consultant);
        $this->simulation($leadX, 'vp');

        $this->actingAs($consultant)->post(route('leads.convert', $leadX->id));

        // The user abandons it and opens «Emitir Propostas» on the homepage
        // for another client (Y): the sector step, not reached via «Anterior».
        $this->get(route('proposal.business-sector'))->assertOk();
        $this->assertArrayNotHasKey('lead_id', session('proposal'));
        $this->assertArrayNotHasKey('lead_prefill', session('proposal'));

        $this->post(route('proposal.business-sector-post'), ['business_sector' => 1]);
        $this->post(route('proposal.insurance-type-post'), ['insurance' => self::FULL_LIFE]);
        $this->get(route('proposal.policyholder-question'))->assertOk();
        $this->post(route('proposal.policyholder-question-post'), ['is_first_insured' => false]);
        $this->get(route('proposal.policyholder'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('stepData', null));

        $this->completeFullLifeSteps();
        $this->post(route('proposal.insurance-submit'))->assertSessionHasNoErrors();

        $this->assertSame(1, Proposal::count());
        $this->assertNull($leadX->fresh()->proposal_id);
    }

    public function test_going_back_from_the_insurance_type_keeps_the_converted_lead(): void
    {
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant);

        $this->actingAs($consultant)->post(route('leads.convert', $lead->id))->assertRedirect(route('proposal.insurance-type'));
        $this->get(route('proposal.insurance-type'))->assertOk();

        $this->withHeader('referer', route('proposal.insurance-type'))
            ->get(route('proposal.business-sector'))->assertOk();

        $this->assertSame($lead->id, session('proposal')['lead_id']);
        $this->assertSame('Carla Teste', session('proposal')['lead_prefill']['name']);
    }

    public function test_a_lead_that_changed_hands_after_the_conversion_is_not_linked(): void
    {
        $this->readyToSubmit();
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant);
        $this->simulation($lead, 'vp');

        $this->actingAs($consultant)->post(route('leads.convert', $lead->id));
        $this->completeFullLifeSteps();

        $newOwner = $this->consultant();
        $lead->update(['owner_id' => $newOwner->id, 'assigned_consultant_id' => $newOwner->id]);

        $this->actingAs($consultant)->post(route('proposal.insurance-submit'))->assertSessionHasNoErrors();

        $this->assertSame(1, Proposal::count(), 'the proposal itself is still emitted');
        $this->assertNull($lead->fresh()->proposal_id);
    }

    public function test_a_second_tab_emitting_another_client_does_not_link_the_converted_lead(): void
    {
        $this->readyToSubmit();
        $consultant = $this->consultant();
        $leadX = $this->insuranceLead($consultant);
        $this->simulation($leadX, 'vp');

        // Tab A converts X; tab B, sharing the session, is filling client Y.
        $this->actingAs($consultant)->post(route('leads.convert', $leadX->id));
        $this->completeFullLifeSteps();
        $proposal = session('proposal');
        $proposal['steps']['proposal.first-insured-person'] = array_merge($proposal['steps']['proposal.first-insured-person'], [
            'name' => 'Rui Outro', 'email' => 'rui@example.com', 'phone_number' => '936000000',
        ]);
        session()->put('proposal', $proposal);

        $this->post(route('proposal.insurance-submit'))->assertSessionHasNoErrors();

        $this->assertSame(1, Proposal::count(), 'the proposal itself is still emitted');
        $this->assertNull($leadX->fresh()->proposal_id);
    }

    public function test_the_policyholder_matches_on_the_name_alone_ignoring_accents_and_case(): void
    {
        $this->readyToSubmit();
        $consultant = $this->consultant();
        $lead = $this->insuranceLead($consultant, ['name' => 'Carla  Testé']);
        $this->simulation($lead, 'vp');

        $this->actingAs($consultant)->post(route('leads.convert', $lead->id));
        $this->completeFullLifeSteps();
        $proposal = session('proposal');
        $proposal['steps']['proposal.first-insured-person'] = array_merge($proposal['steps']['proposal.first-insured-person'], [
            'name' => 'carla teste', 'email' => 'outro@example.com', 'phone_number' => '936000000',
        ]);
        session()->put('proposal', $proposal);

        $this->post(route('proposal.insurance-submit'))->assertSessionHasNoErrors();

        $this->assertSame(Proposal::sole()->id, (int) $lead->fresh()->proposal_id);
    }
}
