<?php

namespace Tests\Feature;

use App\Http\Controllers\CCDocumentController;
use App\Models\User;
use App\Services\CitizenCard\CitizenCardReader;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1556 — with the CC reading on, the Cartão de Cidadão is the first step of
 * each person in the emission wizards: the files are read by the shared
 * reader (a fake model here: no network, synthetic values only), the form gets
 * confirmable suggestions, and the files become that person's CC upload when
 * the form is submitted. With the reading off nothing changes.
 */
class EmissionCitizenCardFirstTest extends TestCase
{
    use RefreshDatabase;

    /** A valid synthetic CC number (check digits pass) and NIF. */
    private const CC = '00000000 0 ZZ4';

    private const NIF = '123456789';

    private User $consultant;

    /** @var list<array> the messages the fake model received */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Http::preventStrayRequests();

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('business_sectors')->insertOrIgnore(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos']);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4, 'business_sector_id' => 1, 'name' => 'Seguro de Vida Pleno', 'slug' => 'vida-pleno-lf1556', 'rv_code' => 'RV04',
        ]);
        DB::table('genders')->insertOrIgnore([['id' => 1, 'name' => 'Masculino'], ['id' => 2, 'name' => 'Feminino']]);

        $this->enable();
        $this->fakeModel($this->answer());
    }

    private function enable(bool $emission = true): void
    {
        config([
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.citizen_card.emission_enabled' => $emission,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
    }

    private function answer(array $over = []): array
    {
        return $over + [
            'document_number' => self::CC,
            'expiry_date' => now()->addYears(4)->format('Y-m-d'),
            'nif' => self::NIF,
            'full_name' => 'MARIA DA SILVA SINTÉTICA',
            'birth_date' => '1985-03-02',
            'nationality' => 'PRT',
            'sex' => 'F',
            'birth_place' => 'LISBOA',
        ];
    }

    private function fakeModel(array $answer): void
    {
        $test = $this;
        $provider = new class($answer, $test) implements MidaProvider {
            public function __construct(private array $answer, private $test)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->test->recordCall($messages);

                return ['content' => json_encode($this->answer), 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(CitizenCardReader::class, new CitizenCardReader($provider));
    }

    public function recordCall(array $messages): void
    {
        $this->calls[] = $messages;
    }

    /** A real (blank, synthetic) PNG: the reader re-encodes images before sending them. */
    private function png(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(40, 25);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function insuranceSession(array $steps = []): void
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $steps + [
                'proposal.business-sector' => ['business_sector' => 1],
                'proposal.insurance-type' => ['insurance' => 4],
                'proposal.policyholder-question' => ['is_first_insured' => false],
            ],
            'current_route' => 'proposal.policyholder-question',
            'previous_route' => 'proposal.insurance-type',
        ]]);
    }

    private function fundingSession(): void
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => ['proposal.business-sector' => ['business_sector' => 2]],
            'current_route' => 'proposal.business-sector',
            'previous_route' => null,
        ]]);
    }

    private function read(string $step, array $over = [])
    {
        return $this->post(route('proposal.cc-first.read'), $over + [
            'step' => $step,
            'front' => $this->png('frente.png'),
            'back' => $this->png('verso.png'),
            'holder_authorised' => '1',
        ], ['Accept' => 'application/json']);
    }

    private function person(array $over = []): array
    {
        return $over + [
            'entity_type' => 'singular',
            'name' => 'Maria da Silva Sintética',
            'taxpayer_number' => self::NIF,
            'email' => 'maria.sintetica@example.invalid',
            'phone_number' => '910000000',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-001',
            'resides_in_portugal' => true,
            'identity_document_type' => 'cc',
            'citizen_card' => self::CC,
            'citizen_card_expiration' => now()->addYears(4)->format('Y-m-d'),
            'birth_date' => '1985-03-02',
            'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa',
            'gender' => 2,
            'marital_status' => 'Solteira',
            'profession' => 'Teste',
            // LF-1773: the holder's step asks for the WhatsApp authorisation.
            'contact_consent_whatsapp' => true,
        ];
    }

    private function ccFirstProp(string $routeName): array
    {
        return $this->get(route($routeName))->assertOk()->viewData('page')['props']['ccFirst'];
    }

    // ── Step order: flag on / off ────────────────────────────────────────

    public function test_with_the_reading_on_the_person_pages_open_with_the_cc_step(): void
    {
        $this->insuranceSession();
        $prop = $this->ccFirstProp('proposal.policyholder');
        $this->assertTrue($prop['enabled']);
        $this->assertSame('proposal.policyholder', $prop['step']);
        $this->assertSame(['front' => null, 'back' => null], $prop['files']);
        $this->assertFalse($prop['stored']);

        $this->fundingSession();
        $this->assertTrue($this->ccFirstProp('proposal.first-holder')['enabled']);
    }

    public function test_with_the_reading_off_the_flow_is_unchanged(): void
    {
        foreach ([
            'services.citizen_card.emission_enabled' => false,
            'services.citizen_card.legal_approved' => false,
            'services.mida.azure.api_key' => '',
        ] as $key => $value) {
            $this->enable();
            config([$key => $value]);
            $this->insuranceSession();
            $this->assertFalse($this->ccFirstProp('proposal.policyholder')['enabled'], $key);
            $this->read('proposal.policyholder')->assertStatus(403);
        }

        $this->assertSame([], $this->calls, 'the model is never called');
        $this->assertSame([], Storage::disk('local')->allFiles(), 'no file is kept');

        // The person form posts as before, without any CC confirmation.
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->post(route('proposal.policyholder-post'), $this->person())->assertSessionHasNoErrors()
            ->assertRedirect(route('proposal.first-insured-person'));
    }

    public function test_trainees_in_mock_mode_never_get_the_reading(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $trainee = User::factory()->create();
        $trainee->assignRole('Trainee');
        $this->actingAs($trainee)->withSession(['proposal' => ['steps' => ['proposal.business-sector' => ['business_sector' => 2]]]]);

        $this->assertFalse(\App\Support\EmissionCitizenCard::enabled());
        $this->read('proposal.first-holder')->assertStatus(403);
        $this->assertSame([], $this->calls);
    }

    // ── Gating refusals ──────────────────────────────────────────────────

    public function test_the_reading_needs_the_consultants_statement_that_the_holder_authorised_it(): void
    {
        $this->insuranceSession();
        $this->read('proposal.policyholder', ['holder_authorised' => ''])->assertStatus(422)
            ->assertJsonPath('message', 'Confirme que o titular autorizou a leitura automática do Cartão de Cidadão.');

        $this->assertSame([], $this->calls, 'refused before the model');
        $this->assertSame([], Storage::disk('local')->allFiles(), 'refused before any file is kept');
    }

    public function test_a_step_of_the_other_wizard_or_an_unknown_step_is_refused(): void
    {
        $this->fundingSession();
        $this->read('proposal.policyholder')->assertStatus(409);
        $this->read('proposal.funding-details')->assertStatus(422);

        $this->assertSame([], $this->calls);
    }

    public function test_a_file_that_is_not_an_image_or_pdf_is_refused(): void
    {
        $this->insuranceSession();
        $this->read('proposal.policyholder', ['front' => UploadedFile::fake()->create('cc.docx', 10, 'application/msword')])
            ->assertStatus(422)->assertJsonPath('message', 'A frente tem de ser uma imagem JPG/PNG ou um PDF.');
        $this->assertSame([], $this->calls);
    }

    // ── LF-1773: the read is recorded (when + who, never what) ───────────

    public function test_a_read_sent_to_the_model_is_noted_with_when_and_who_only(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        $this->insuranceSession();
        $this->travelTo(now()->setDate(2026, 11, 19)->setTime(10, 0));

        // Refused declaration / invalid file: nothing goes to the model, nothing is noted.
        $this->read('proposal.policyholder', ['holder_authorised' => ''])->assertStatus(422);
        $this->read('proposal.policyholder', ['front' => UploadedFile::fake()->create('cc.docx', 10, 'application/msword')])->assertStatus(422);
        $this->assertArrayNotHasKey('cc_reads_pending', session('proposal'));

        $this->read('proposal.policyholder')->assertOk();
        $this->assertCount(1, $this->calls);
        $pending = session('proposal')['cc_reads_pending']['proposal.policyholder'];
        $this->assertSame(['at', 'by'], array_keys($pending));
        $this->assertSame($this->consultant->id, $pending['by']);
        // Nothing of what was read is kept.
        $this->assertStringNotContainsString('MARIA DA SILVA SINTÉTICA', json_encode(session('proposal'), JSON_UNESCAPED_UNICODE));

        // Read again later: the earliest read stays.
        $this->travel(5)->minutes();
        $this->read('proposal.policyholder')->assertOk();
        $this->assertSame($pending['at'], session('proposal')['cc_reads_pending']['proposal.policyholder']['at']);
    }

    public function test_with_the_rgpd_flag_off_no_read_is_noted(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => false]);
        $this->insuranceSession();
        $this->read('proposal.policyholder')->assertOk();

        $this->assertArrayNotHasKey('cc_reads_pending', session('proposal'));
    }

    public function test_on_submit_the_read_lands_on_that_persons_consent_row_only(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        \Illuminate\Support\Facades\Notification::fake();
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();
        $this->post(route('proposal.policyholder-post'), $this->person(['cc_read_reviewed' => true]))->assertSessionHasNoErrors();
        $this->assertSame(['at', 'by', 'fingerprint'], array_keys(session('proposal')['cc_reads']['proposal.policyholder']));

        $proposal = session('proposal');
        $proposal['steps']['proposal.first-insured-person'] = $this->person([
            'name' => 'Diana Segura', 'taxpayer_number' => '200000006', 'citizen_card' => '11111111', 'email' => 'diana@example.invalid',
            'weight' => 70, 'height' => 170, 'health_issues' => 'Nenhum', 'family_relationship_id' => 1,
        ]);
        $proposal['steps']['proposal.full-life-insurance-step-1'] = [
            'iban' => 'PT50000000000000000000000', 'payment_splitting' => 1, 'start_date' => '2026-11-01', 'insured_amount' => 50000, 'selected_coverages' => [],
        ];
        $proposal['current_route'] = 'proposal.insurance-cc-upload';
        $this->withSession(['proposal' => $proposal])->post(route('proposal.insurance-submit'))->assertRedirect();

        $holderConsent = \App\Models\InsuranceRgpdConsent::whereNotNull('policyholder_id')->sole();
        $this->assertNotNull($holderConsent->emission_cc_read_at);
        $this->assertSame($this->consultant->id, (int) $holderConsent->emission_cc_read_by);
        $this->assertNull(\App\Models\InsuranceRgpdConsent::whereNotNull('insured_person_id')->sole()->emission_cc_read_at, 'no read for the insured person');
    }

    /** Review F5: a separate holder's read, then the consultant goes back and makes the holder the 1st insured: the abandoned read never lands. */
    public function test_an_abandoned_separate_holder_read_is_not_written_onto_the_real_holder(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        \Illuminate\Support\Facades\Notification::fake();
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();
        $this->post(route('proposal.policyholder-post'), $this->person(['cc_read_reviewed' => true]))->assertSessionHasNoErrors();
        $this->assertArrayHasKey('proposal.policyholder', session('proposal')['cc_reads'], 'premise: the separate holder was read');

        // Back: the holder is the 1st insured person after all (no read in that step).
        // The abandoned holder's uploads go (the stale-documents guard covers them); its read record stays behind.
        $proposal = session('proposal');
        unset($proposal['cc_first']['proposal.policyholder'], $proposal['cc_documents']['proposal.policyholder']);
        $proposal['cc_documents'] = array_filter((array) ($proposal['cc_documents'] ?? []), fn ($k) => ! str_contains((string) $k, 'policyholder'), ARRAY_FILTER_USE_KEY);
        $proposal['steps']['proposal.policyholder-question'] = ['is_first_insured' => true];
        $proposal['steps']['proposal.first-insured-person'] = $this->person([
            'name' => 'Diana Segura', 'taxpayer_number' => '200000006', 'citizen_card' => '11111111', 'email' => 'diana@example.invalid',
            'weight' => 70, 'height' => 170, 'health_issues' => 'Nenhum', 'family_relationship_id' => 1,
        ]);
        $proposal['steps']['proposal.full-life-insurance-step-1'] = [
            'iban' => 'PT50000000000000000000000', 'payment_splitting' => 1, 'start_date' => '2026-11-01', 'insured_amount' => 50000, 'selected_coverages' => [],
        ];
        $proposal['current_route'] = 'proposal.insurance-cc-upload';
        $this->withSession(['proposal' => $proposal])->post(route('proposal.insurance-submit'))->assertRedirect();

        $this->assertNull(\App\Models\InsuranceRgpdConsent::whereNotNull('policyholder_id')->sole()->emission_cc_read_at);
    }

    /** Holder = 1st insured: the read of that step lands on the one (policyholder) consent row. */
    public function test_when_the_holder_is_the_first_insured_person_the_read_lands_on_the_single_row(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        \Illuminate\Support\Facades\Notification::fake();
        \App\Models\GeneralSetting::setValue('cc_upload_mandatory', false);
        DB::table('proposal_statuses')->insert(['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1]);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
        $this->insuranceSession(['proposal.policyholder-question' => ['is_first_insured' => true]]);
        $this->get(route('proposal.first-insured-person'))->assertOk();
        $this->read('proposal.first-insured-person')->assertOk();
        $this->post(route('proposal.first-insured-person-post'), $this->person([
            'cc_read_reviewed' => true, 'weight' => 70, 'height' => 170, 'health_issues' => 'Nenhum', 'add_new_insured_person' => 0,
        ]))->assertSessionHasNoErrors();

        $proposal = session('proposal');
        $proposal['steps']['proposal.full-life-insurance-step-1'] = [
            'iban' => 'PT50000000000000000000000', 'payment_splitting' => 1, 'start_date' => '2026-11-01', 'insured_amount' => 50000, 'selected_coverages' => [],
        ];
        $proposal['current_route'] = 'proposal.insurance-cc-upload';
        $this->withSession(['proposal' => $proposal])->post(route('proposal.insurance-submit'))->assertRedirect();

        $consent = \App\Models\InsuranceRgpdConsent::sole();
        $this->assertNotNull($consent->policyholder_id);
        $this->assertNotNull($consent->emission_cc_read_at);
    }

    /** The person in the step changed after the read (another NIF): the read no longer belongs to them. */
    public function test_a_read_of_someone_no_longer_in_the_step_is_not_kept(): void
    {
        config(['services.insurance_rgpd.consent_enabled' => true]);
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();
        $this->post(route('proposal.policyholder-post'), $this->person(['cc_read_reviewed' => true]))->assertSessionHasNoErrors();

        $proposal = session('proposal');
        $this->assertArrayHasKey('proposal.policyholder', \App\Support\EmissionCitizenCard::boundReads($proposal));
        $proposal['steps']['proposal.policyholder']['taxpayer_number'] = '200000006';
        $this->assertSame([], \App\Support\EmissionCitizenCard::boundReads($proposal));
    }

    // ── Reading and prefill suggestions ──────────────────────────────────

    public function test_the_insurance_person_gets_every_validated_field_as_a_suggestion(): void
    {
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();

        $response = $this->read('proposal.policyholder')->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([
            'name' => 'Maria da Silva Sintética',
            'taxpayer_number' => self::NIF,
            'citizen_card' => self::CC,
            'citizen_card_expiration' => now()->addYears(4)->format('Y-m-d'),
            'birth_date' => '1985-03-02',
            'citizenship' => 'Portuguesa',
            'gender' => 2,
            'place_of_birth' => 'Lisboa',
        ], $response->json('suggestions'));
        $this->assertSame('frente.png', $response->json('files.front.name'));
        $this->assertSame('verso.png', $response->json('files.back.name'));

        // Both faces went to the model, re-encoded as PNG.
        $this->assertCount(1, $this->calls);
        $images = array_filter($this->calls[0][1]['content'], fn ($part) => $part['type'] === 'image_url');
        $this->assertCount(2, $images);

        // Nothing read stays in the session: only the files and «suggested».
        $pending = session('proposal')['cc_first']['proposal.policyholder'];
        $this->assertSame(['front', 'back', 'suggested'], array_keys($pending));
        $this->assertTrue($pending['suggested']);
        $this->assertStringNotContainsString('Sintética', json_encode(session('proposal')['cc_first']));
        $this->assertStringNotContainsString(self::NIF, json_encode(session('proposal')['cc_first']));
        $this->assertCount(2, Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));
    }

    public function test_values_that_fail_validation_are_dropped(): void
    {
        $this->fakeModel($this->answer([
            'document_number' => '00000000 0 ZZ5', // wrong check digit
            'nif' => '123456780',                  // wrong check digit
            'expiry_date' => now()->subDay()->format('Y-m-d'),
            'nationality' => 'ESP',
            'sex' => 'X',
            'birth_place' => 'L1sb0a',
        ]));
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();

        $suggestions = $this->read('proposal.policyholder')->assertOk()->json('suggestions');

        $this->assertSame(['name', 'birth_date'], array_keys($suggestions));
    }

    public function test_the_funding_holder_only_gets_name_and_birth_date(): void
    {
        $this->fundingSession();
        $this->get(route('proposal.first-holder'))->assertOk();

        $suggestions = $this->read('proposal.first-holder')->assertOk()->json('suggestions');

        $this->assertSame(['name' => 'Maria da Silva Sintética', 'birth_date' => '1985-03-02'], $suggestions);
    }

    public function test_a_reading_that_finds_nothing_keeps_the_files_and_says_so(): void
    {
        $this->fakeModel(array_fill_keys(array_keys($this->answer()), null));
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();

        $response = $this->read('proposal.policyholder')->assertOk();

        $this->assertSame([], (array) $response->json('suggestions'));
        $this->assertStringContainsString('preencha os dados manualmente', $response->json('message'));
        $this->assertFalse(session('proposal')['cc_first']['proposal.policyholder']['suggested']);
        // No suggestion: the form needs no CC confirmation.
        $this->post(route('proposal.policyholder-post'), $this->person())->assertSessionHasNoErrors();
    }

    // ── Never submitted unseen; the files become the person's CC ─────────

    public function test_the_insurance_form_needs_the_review_and_then_owns_the_files(): void
    {
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();

        $this->post(route('proposal.policyholder-post'), $this->person())
            ->assertSessionHasErrors(['cc_read_reviewed' => 'Confirme que verificou os dados lidos do Cartão de Cidadão antes de continuar.']);
        $this->assertArrayNotHasKey('proposal.policyholder', session('proposal')['steps']);

        $this->post(route('proposal.policyholder-post'), $this->person(['cc_read_reviewed' => true]))
            ->assertSessionHasNoErrors()->assertRedirect(route('proposal.first-insured-person'));

        $proposal = session('proposal');
        $this->assertArrayNotHasKey('cc_read_reviewed', $proposal['steps']['proposal.policyholder']);
        $this->assertArrayNotHasKey('proposal.policyholder', $proposal['cc_first'] ?? []);
        $front = $proposal['cc_documents']['policyholder_0_cc_front'];
        $this->assertSame('proposal.policyholder', $front['titular_step']);
        $this->assertSame(CCDocumentController::insuranceTitularToken('proposal.policyholder', $proposal['steps']['proposal.policyholder']), $front['titular_fingerprint']);
        $this->assertArrayHasKey('policyholder_0_cc_back', $proposal['cc_documents']);

        // The last step (LF-100554 reconcile) keeps them as this person's CC.
        [$reconciled, $discarded] = CCDocumentController::reconcileInsuranceSessionDocuments($proposal);
        $this->assertSame([], $discarded);
        $this->assertSame(['policyholder_0_cc_front', 'policyholder_0_cc_back'], array_keys($reconciled['cc_documents']));
    }

    public function test_a_person_that_hands_in_another_document_drops_the_cc_files(): void
    {
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();

        $this->post(route('proposal.policyholder-post'), $this->person([
            'identity_document_type' => 'passport', 'citizen_card' => 'AB123456', 'cc_read_reviewed' => true,
        ]))->assertSessionHasNoErrors();

        $this->assertSame([], session('proposal')['cc_documents'] ?? []);
        $this->assertSame([], Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));
    }

    public function test_the_funding_holder_needs_the_review_and_then_owns_the_files(): void
    {
        $this->fundingSession();
        $this->get(route('proposal.first-holder'))->assertOk();
        $this->read('proposal.first-holder')->assertOk();
        $holder = [
            'name' => 'Maria da Silva Sintética', 'birth_date' => '1985-03-02',
            'email' => 'maria.sintetica@example.invalid', 'phone_number' => '910000000', 'add_next_holder' => false,
        ];

        $this->post(route('proposal.first-holder-post'), $holder)->assertSessionHasErrors('cc_read_reviewed');

        $this->post(route('proposal.first-holder-post'), $holder + ['cc_read_reviewed' => true])
            ->assertSessionHasNoErrors()->assertRedirect(route('proposal.funding-details'));
        $documents = session('proposal')['cc_documents'];
        $this->assertSame(['account_holder_0_cc_front', 'account_holder_0_cc_back'], array_keys($documents));
        $this->assertSame(0, $documents['account_holder_0_cc_front']['titular_index']);
    }

    /** LF-1591 — the CC read at the holder step is still hers on the CC page (it carried no owner, so the page dropped it). */
    public function test_the_funding_holders_cc_from_the_reading_survives_the_cc_page(): void
    {
        $this->fundingSession();
        $this->get(route('proposal.first-holder'))->assertOk();
        $this->read('proposal.first-holder')->assertOk();
        $this->post(route('proposal.first-holder-post'), [
            'name' => 'Maria da Silva Sintética', 'birth_date' => '1985-03-02',
            'email' => 'maria.sintetica@example.invalid', 'phone_number' => '910000000', 'add_next_holder' => false,
            'cc_read_reviewed' => true,
        ])->assertSessionHasNoErrors();

        $props = $this->get(route('proposal.funding-cc-upload'))->assertOk()->viewData('page')['props'];
        $this->assertCount(2, $props['existingDocuments']);
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertCount(2, Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));
    }

    public function test_discarding_the_cc_step_deletes_its_files(): void
    {
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();
        $this->assertCount(2, Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));

        $this->deleteJson(route('proposal.cc-first.discard'), ['step' => 'proposal.policyholder'])->assertOk();

        $this->assertSame([], Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));
        $this->assertArrayNotHasKey('proposal.policyholder', session('proposal')['cc_first'] ?? []);
        $this->post(route('proposal.policyholder-post'), $this->person())->assertSessionHasNoErrors();
    }

    /**
     * Review MED-2 — a CC read for the policyholder, who then turns out to be
     * a company: the page hides the CC step and the review box, so the server
     * must not ask for it; the CC files are dropped.
     */
    public function test_a_company_policyholder_after_a_reading_needs_no_review_and_drops_the_files(): void
    {
        $this->insuranceSession();
        $this->get(route('proposal.policyholder'))->assertOk();
        $this->read('proposal.policyholder')->assertOk();
        $this->assertCount(2, Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));

        $this->post(route('proposal.policyholder-post'), [
            'entity_type' => 'company',
            'name' => 'Empresa Sintética, Lda.',
            'taxpayer_number' => '500000000',
            'email' => 'empresa.sintetica@example.invalid',
            'phone_number' => '210000000',
            'address' => 'Rua das Empresas 1',
            'zip_code' => '1000-001',
            'resides_in_portugal' => true,
            'contact_consent_whatsapp' => true,
        ])->assertSessionHasNoErrors()->assertRedirect(route('proposal.first-insured-person'));

        $proposal = session('proposal');
        $this->assertArrayNotHasKey('proposal.policyholder', $proposal['cc_first'] ?? []);
        $this->assertSame([], $proposal['cc_documents'] ?? []);
        $this->assertSame([], Storage::disk('local')->allFiles(CCDocumentController::CC_TEMP_DIR));
    }

    /** Review LOW-1 — the model is asked only for what the wizard's form uses. */
    public function test_the_funding_reading_asks_the_model_only_for_name_and_birth_date(): void
    {
        $this->fundingSession();
        $this->get(route('proposal.first-holder'))->assertOk();
        $this->read('proposal.first-holder')->assertOk();

        $prompt = $this->calls[0][0]['content'];
        $this->assertStringContainsString('"full_name"', $prompt);
        $this->assertStringContainsString('"birth_date"', $prompt);
        foreach (['document_number', 'nif', 'nationality', 'sex', 'birth_place', 'expiry_date'] as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $prompt, $key);
        }
    }
}
