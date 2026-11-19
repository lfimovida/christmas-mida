<?php

namespace Tests\Feature;

use App\Models\InsuranceRgpdConsent;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1773 (B, Ricardo 19/11/2026) — the insurance RGPD consent in two: the
 * required purpose (analyse and issue the proposal) and the optional
 * automatic CC reading. Accepted without the reading: the proposal goes on,
 * the CC copies stay, and the after-submission reading is refused for that
 * person only. Synthetic data; the model is never called.
 */
class InsuranceRgpdCcReadingChoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('private');
        Notification::fake();
        Http::preventStrayRequests();

        foreach (['Consultant', 'CEO', 'CreditManager', 'AdministrativeCoordinator', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create(['can_access_insurance' => true]);
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('insurance_types')->insertOrIgnore(['id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1773b', 'rv_code' => 'RV04']);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);

        config([
            'services.insurance_rgpd.consent_enabled' => true,
            'services.insurance_rgpd.person_edit_enabled' => true,
            'services.insurance_contact_consent.enabled' => false,
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
    }

    private function person(string $name, string $nif): array
    {
        return [
            'name' => $name, 'taxpayer_number' => $nif, 'email' => "pessoa.{$nif}@example.invalid", 'phone_number' => '910000000',
            'address' => 'Rua de Teste 1', 'zip_code' => '1000-001', 'identity_document_type' => 'cc', 'citizen_card' => "1{$nif}",
            'citizen_card_expiration' => '2030-01-01', 'birth_date' => '1980-01-01', 'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa', 'gender' => 1, 'marital_status' => 'Solteiro', 'profession' => 'Teste',
        ];
    }

    /** Holder (not insured) + one insured person. */
    private function proposal(): Proposal
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => false],
                'proposal.policyholder' => $this->person('Tiago Tomador', '200000001') + ['entity_type' => 'singular'],
                'proposal.first-insured-person' => $this->person('Diana Primeira', '200000002'),
                'proposal.full-life-insurance-step-1' => ['iban' => 'PT50000000000000000000000', 'payment_splitting' => 1, 'start_date' => '2026-11-01', 'insured_amount' => 50000, 'selected_coverages' => []],
            ],
            'cc_documents' => [], 'current_route' => 'proposal.insurance-cc-upload', 'previous_route' => 'proposal.full-life-insurance-step-1',
        ]])->post(route('proposal.insurance-submit'));
        auth()->logout();

        return Proposal::query()->latest('id')->firstOrFail();
    }

    private function consentOf(Proposal $proposal, string $name): InsuranceRgpdConsent
    {
        return InsuranceRgpdConsent::where('proposal_id', $proposal->id)->where('client_name', $name)->firstOrFail();
    }

    private function ccDocument(Proposal $proposal, InsuranceRgpdConsent $consent): \App\Models\Document
    {
        $path = 'cc/'.$proposal->id.'-'.$consent->id.'.jpg';
        Storage::disk('private')->put($path, 'x');

        return \App\Models\Document::create([
            'proposal_id' => $proposal->id, 'insured_person_id' => $consent->insured_person_id, 'policyholder_id' => $consent->policyholder_id,
            'name' => 'cc.jpg', 'path' => $path, 'size' => 1, 'document_type' => 'cc', 'identity_document_type' => 'cc', 'document_side' => 'front', 'is_sensitive' => true,
        ]);
    }

    private function extract(Proposal $proposal, InsuranceRgpdConsent $consent, \App\Models\Document $document)
    {
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        return $this->actingAs($ceo)->postJson(route('proposal.insurance-cc-ocr.extract', [
            'id' => $proposal->id, 'type' => 'insured_person', 'personId' => $consent->insured_person_id, 'documentId' => $document->id,
        ]));
    }

    public function test_accepting_only_the_required_purpose_keeps_the_proposal_and_the_copies_but_refuses_the_reading_for_that_person(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $document = $this->ccDocument($proposal, $diana);
        $status = $proposal->proposal_status_id;

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true])->assertRedirect()->assertSessionHasNoErrors();

        $diana->refresh();
        $this->assertNotNull($diana->signed_at);
        $this->assertFalse($diana->cc_reading_accepted);
        $this->assertSame($status, $proposal->fresh()->proposal_status_id);
        $this->assertTrue(Storage::disk('private')->exists($document->path), 'the CC copy serves the required purpose and stays');
        $this->assertSame(InsuranceRgpdConsent::CC_READING_DECLINED, InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        $this->extract($proposal, $diana, $document)->assertStatus(409)->assertJsonPath('reason', 'rgpd_consent');

        $this->get(route('public.insurance-rgpd.show', ['token' => $diana->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted')->where('ccReadingDeclined', true));
        $this->actingAs($this->consultant)->get(route('proposal.review-insurance-specific', ['id' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('insuranceRgpd.people.1.cc_reading_declined', true)
                ->where('insuranceRgpd.people.1.cc_reading_block', 'Esta pessoa não autorizou a leitura automática do CC.')
                ->where('insuranceRgpd.people.0.cc_reading_declined', false));
    }

    public function test_accepting_the_reading_too_or_an_older_row_without_the_answer_allows_it(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');
        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['terms_accepted' => true, 'cc_reading' => true])->assertRedirect();

        $this->assertTrue($diana->fresh()->cc_reading_accepted);
        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));

        // Signed before the split (NULL): read as accepted.
        $diana->forceFill(['cc_reading_accepted' => null])->save();
        $this->assertNull(InsuranceRgpdConsent::ocrRefusal($proposal, 'insured_person', (int) $diana->insured_person_id));
    }

    public function test_the_cc_reading_answer_is_not_required_but_the_required_purpose_is(): void
    {
        $proposal = $this->proposal();
        $diana = $this->consentOf($proposal, 'Diana Primeira');

        $this->post(route('public.insurance-rgpd.accept', ['token' => $diana->token]), ['cc_reading' => true])->assertSessionHasErrors('terms_accepted');
        $this->assertNull($diana->fresh()->signed_at);
    }

    public function test_the_required_purpose_names_the_health_data_only_for_an_insured_person(): void
    {
        $proposal = $this->proposal();

        $this->get(route('public.insurance-rgpd.show', ['token' => $this->consentOf($proposal, 'Diana Primeira')->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('healthData', true)->where('ccReadingDeclined', false));
        $this->get(route('public.insurance-rgpd.show', ['token' => $this->consentOf($proposal, 'Tiago Tomador')->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('healthData', false));
    }
}
