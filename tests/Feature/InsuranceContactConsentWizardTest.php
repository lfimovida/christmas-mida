<?php

namespace Tests\Feature;

use App\Models\ClientContactConsent;
use App\Models\Policyholder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1773 — the emission wizard asks the consultant, on the policyholder's own
 * step, whether the client authorises email and WhatsApp; both answers are
 * required and saved as the first history rows when the proposal is issued.
 */
class InsuranceContactConsentWizardTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create(['name' => 'Consultora Teste']);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1773', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        // The identity documents are not what this card tests.
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);
    }

    // ---- the holder's step refuses without both answers --------------------

    public function test_the_holder_step_refuses_without_both_answers(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');

        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular', 'resides_in_portugal' => 1])
            ->assertSessionHasErrors([
                'contact_consent_email' => 'Responde às duas perguntas para continuar.',
                'contact_consent_whatsapp' => 'Responde às duas perguntas para continuar.',
            ]);

        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular', 'resides_in_portugal' => 1, 'contact_consent_email' => true])
            ->assertSessionHasErrors(['contact_consent_whatsapp'])
            ->assertSessionDoesntHaveErrors(['contact_consent_email']);
    }

    public function test_the_holder_step_keeps_the_answers_for_the_way_back(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');

        $this->post(route('proposal.policyholder-post'), $this->person('Tiago Tomador', '300000001') + [
            'entity_type' => 'singular', 'resides_in_portugal' => 1, 'contact_consent_email' => true, 'contact_consent_whatsapp' => false,
        ])->assertRedirect(route('proposal.first-insured-person'))->assertSessionHasNoErrors();

        $step = session('proposal')['steps']['proposal.policyholder'];
        $this->assertTrue($step['contact_consent_email']);
        $this->assertFalse($step['contact_consent_whatsapp']);

        $this->get(route('proposal.policyholder'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('stepData.contact_consent_email', true)
            ->where('stepData.contact_consent_whatsapp', false));
    }

    public function test_a_company_holder_is_asked_too(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.policyholder');

        $this->post(route('proposal.policyholder-post'), [
            'entity_type' => 'company', 'name' => 'Empresa Teste, Lda', 'taxpayer_number' => '500000000',
            'email' => 'empresa@example.invalid', 'phone_number' => '910000000', 'address' => 'Rua 1', 'zip_code' => '1000-001',
            'resides_in_portugal' => 1,
        ])->assertSessionHasErrors(['contact_consent_email', 'contact_consent_whatsapp']);
    }

    /** Holder = first insured: the «tomador» step is skipped, so the first insured person's step asks. */
    public function test_when_the_holder_is_the_first_insured_person_that_step_asks(): void
    {
        $this->startWizard(firstInsured: true, upTo: 'proposal.first-insured-person');

        $this->post(route('proposal.first-insured-person-post'), $this->insuredForm('Diana Primeira', '300000002'))
            ->assertSessionHasErrors(['contact_consent_email', 'contact_consent_whatsapp']);
    }

    /** A first insured person who is not the holder is not asked (the holder's step was). */
    public function test_an_insured_person_who_is_not_the_holder_is_not_asked(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.first-insured-person');

        $this->post(route('proposal.first-insured-person-post'), $this->insuredForm('Diana Primeira', '300000002'))
            ->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('contact_consent_email', session('proposal')['steps']['proposal.first-insured-person']);
    }

    // ---- issuing the proposal records the answers --------------------------

    public function test_issuing_records_the_consultants_answers_on_the_separate_holder(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_email' => true, 'contact_consent_whatsapp' => false]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = Policyholder::sole();
        $this->assertSame('Tiago Tomador', $holder->name);
        $this->assertSame(['email' => true, 'whatsapp' => false], ClientContactConsent::currentFor($holder));
        $this->assertDatabaseHas('client_contact_consents', [
            'consentable_id' => $holder->id,
            'channel' => 'email',
            'granted' => true,
            'source' => ClientContactConsent::SOURCE_CONSULTANT_DECLARED,
            'consent_text' => 'O cliente autoriza ser contactado por email sobre esta proposta?',
            'recorded_by' => $this->consultant->id,
        ]);
    }

    public function test_issuing_records_the_answers_when_the_holder_is_the_first_insured_person(): void
    {
        $this->startWizard(firstInsured: true, upTo: 'proposal.insurance-cc-upload', holderConsent: ['contact_consent_email' => false, 'contact_consent_whatsapp' => true]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = Policyholder::sole();
        $this->assertSame('Diana Primeira', $holder->name);
        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertSame(2, ClientContactConsent::count(), 'only the holder is recorded, not the other insured people');
    }

    /** A draft saved before LF-1773 has no answers: issued as «por perguntar», nothing invented. */
    public function test_an_old_draft_without_answers_is_issued_as_not_asked(): void
    {
        $this->startWizard(firstInsured: false, upTo: 'proposal.insurance-cc-upload');

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['email' => null, 'whatsapp' => null], ClientContactConsent::currentFor(Policyholder::sole()));
        $this->assertSame(0, ClientContactConsent::count());
    }

    // ---- helpers -----------------------------------------------------------

    private function person(string $name, string $nif): array
    {
        return [
            'name' => $name,
            'taxpayer_number' => $nif,
            'email' => "titular.{$nif}@example.invalid",
            'phone_number' => '910000000',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-001',
            'identity_document_type' => 'cc',
            'citizen_card' => "1{$nif}",
            'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-01-01',
            'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa',
            'gender' => 1,
            'marital_status' => 'Solteiro',
            'profession' => 'Teste',
        ];
    }

    private function insuredForm(string $name, string $nif): array
    {
        return $this->person($name, $nif) + [
            'resides_in_portugal' => 1,
            'weight' => 70,
            'height' => 170,
            'health_issues' => 'Nenhum',
            'add_new_insured_person' => 0,
        ];
    }

    /**
     * The wizard's session as the earlier steps leave it, stopped before
     * $upTo. $holderConsent goes on the holder's own step.
     */
    private function startWizard(bool $firstInsured, string $upTo, array $holderConsent = []): void
    {
        $holderStep = $firstInsured ? 'proposal.first-insured-person' : 'proposal.policyholder';
        $all = [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => $firstInsured],
        ];
        if (! $firstInsured) {
            $all['proposal.policyholder'] = $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular'];
        }
        $all['proposal.first-insured-person'] = $this->person('Diana Primeira', '300000002');
        $all['proposal.full-life-insurance-step-1'] = [
            'iban' => 'PT50000000000000000000000',
            'payment_splitting' => 1,
            'start_date' => '2026-11-01',
            'insured_amount' => 50000,
            'selected_coverages' => [],
        ];
        $all[$holderStep] += $holderConsent;

        $order = array_keys($all);
        $cut = array_search($upTo, $order, true);
        $steps = $cut === false ? $all : array_slice($all, 0, $cut, true);

        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $steps,
            'current_route' => $upTo,
            'previous_route' => $cut === false ? 'proposal.full-life-insurance-step-1' : ($order[$cut - 1] ?? 'proposal.policyholder-question'),
        ]]);

        if ($cut !== false) {
            $this->get(route($upTo))->assertOk();
        }
    }
}
