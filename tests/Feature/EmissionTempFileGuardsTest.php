<?php

namespace Tests\Feature;

use App\Http\Controllers\CCDocumentController;
use App\Http\Controllers\FundingProposalEmissionController;
use App\Models\Document;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100554 — every place that deletes, copies or counts a temp file of the
 * emission session only trusts files this session uploaded (its own folder,
 * see CCDocumentController::ownedTempPath()). One test per guard: each goes
 * red when that guard is taken out.
 */
class EmissionTempFileGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'Lf100554GuardsGuardsGuardsGuardsGuards00';
    private const VICTIM = 'private/proposals/x.pdf';

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');
        Mail::fake();

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos'],
        ]);
        DB::table('proposal_statuses')->insert([
            ['name' => 'Pendente de validação', 'slug' => 'insurance-pending-validation', 'business_sector_id' => 1],
            ['name' => 'Pendente de validação', 'slug' => 'funding-pending-validation', 'business_sector_id' => 2],
        ]);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4,
            'business_sector_id' => 1,
            'name' => 'Seguro de Vida Pleno',
            'slug' => 'vida-pleno-lf100554g',
            'rv_code' => 'RV04',
        ]);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);

        Storage::disk('local')->put(self::VICTIM, 'another client\'s document');
    }

    private function diana(): array
    {
        return [
            'name' => 'Diana Primeira',
            'taxpayer_number' => '500000002',
            'email' => 'diana@example.invalid',
            'phone_number' => '910000000',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-001',
            'identity_document_type' => 'cc',
            'citizen_card' => '1500000002',
            'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-01-01',
            'place_of_birth' => 'Lisboa',
            'citizenship' => 'Portuguesa',
            'gender' => 1,
            'marital_status' => 'Solteiro',
            'profession' => 'Teste',
        ];
    }

    private function insuranceSteps(): array
    {
        return [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->diana(),
            'proposal.full-life-insurance-step-1' => [
                'iban' => 'PT50000000000000000000000',
                'payment_splitting' => 1,
                'start_date' => '2026-11-01',
                'insured_amount' => 50000,
                'selected_coverages' => [],
            ],
        ];
    }

    private function fundingSteps(): array
    {
        return [
            'proposal.business-sector' => ['business_sector' => 2],
            'proposal.first-holder' => [
                'name' => 'Rita Titular',
                'birth_date' => '1980-01-01',
                'email' => 'rita@example.invalid',
                'phone_number' => '910000001',
            ],
            'proposal.funding-details' => ['requested_capital' => 100000, 'financing_type' => 'habitacao'],
        ];
    }

    private function entry(string $type, int $index, string $side, ?string $path, bool $isMock = false): array
    {
        $entry = [
            'temp_path' => $path,
            'original_name' => "doc_{$side}.jpg",
            'size' => 10,
            'mime_type' => 'image/jpeg',
            'titular_type' => $type,
            'titular_index' => $index,
            'document_type' => 'cc',
            'side' => $side,
            'is_mock' => $isMock,
        ];
        if ($type === 'policyholder') {
            $entry += [
                'titular_step' => 'proposal.first-insured-person',
                'titular_fingerprint' => CCDocumentController::insuranceTitularToken('proposal.first-insured-person', $this->diana()),
                'titular_name' => 'Diana Primeira',
            ];
        }

        return $entry;
    }

    private function wizardSession(array $steps, array $extra = []): void
    {
        $this->actingAs($this->consultant)->withSession([
            'emission_temp_owner' => self::OWNER,
            'proposal' => ['steps' => $steps, 'current_route' => 'proposal.insurance-cc-upload', 'previous_route' => 'proposal.full-life-insurance-step-1'] + $extra,
        ]);
    }

    private function assertVictimUntouched(): void
    {
        Storage::disk('local')->assertExists(self::VICTIM);
        $this->assertSame(0, Document::query()->count(), 'a foreign file was copied into a process');
    }

    /** A real funding proposal, emitted without documents. */
    private function emittedFundingProposal(): Proposal
    {
        GeneralSetting::setValue('cc_upload_mandatory_funding', false);
        $this->wizardSession($this->fundingSteps());
        $this->post(route('proposal.funding-emit-post'))->assertRedirect()->assertSessionHasNoErrors();

        return Proposal::query()->latest('id')->firstOrFail();
    }

    // ——— Funding: the page and the mandatory check ———

    public function test_funding_page_drops_entries_this_session_did_not_upload_and_mandatory_counts_them_missing(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory_funding', true);
        $this->wizardSession($this->fundingSteps(), ['cc_documents' => [
            'account_holder_0_cc_front' => $this->entry('account_holder', 0, 'front', self::VICTIM),
            'account_holder_0_cc_back' => $this->entry('account_holder', 0, 'back', 'temp/identity-documents/old_layout.jpg'),
        ]]);

        $this->get(route('proposal.funding-cc-upload'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('existingDocuments', [])
                ->where('discardedIdentityDocuments', ['Rita Titular']));

        $this->post(route('proposal.funding-emit-post'))
            ->assertStatus(422)
            ->assertExactJson(['error' => 'Documentos de identificação em falta']);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertVictimUntouched();
    }

    public function test_funding_submit_without_the_page_refuses_entries_this_session_did_not_upload(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory_funding', true);
        $this->wizardSession($this->fundingSteps(), ['cc_documents' => [
            'account_holder_0_cc_front' => $this->entry('account_holder', 0, 'front', self::VICTIM),
            'account_holder_0_cc_back' => $this->entry('account_holder', 0, 'back', self::VICTIM),
        ]]);

        $this->post(route('proposal.funding-emit-post'))
            ->assertStatus(422)
            ->assertExactJson(['error' => CCDocumentController::discardedIdentityDocumentsMessage(['Rita Titular'])]);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertVictimUntouched();
    }

    public function test_funding_submit_copy_refuses_a_foreign_path(): void
    {
        $proposal = $this->emittedFundingProposal();

        // The copy step itself, past the reconcile (defence in depth).
        $copy = new \ReflectionMethod(FundingProposalEmissionController::class, 'processCCDocumentsFromSession');
        $copy->invoke(app(FundingProposalEmissionController::class), $proposal, [
            'steps' => $this->fundingSteps(),
            'cc_documents' => ['account_holder_0_cc_front' => $this->entry('account_holder', 0, 'front', self::VICTIM)],
        ]);

        $this->assertVictimUntouched();
    }

    // ——— Mock entries outside mock mode ———

    public function test_an_entry_with_no_file_outside_mock_mode_does_not_satisfy_mandatory_cc(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', true);
        $this->wizardSession($this->insuranceSteps(), ['cc_documents' => [
            'policyholder_0_cc_front' => $this->entry('policyholder', 0, 'front', null, true),
            'policyholder_0_cc_back' => $this->entry('policyholder', 0, 'back', null, true),
        ]]);

        $this->post(route('proposal.insurance-submit'))
            ->assertStatus(422)
            ->assertExactJson(['error' => CCDocumentController::discardedIdentityDocumentsMessage(['Diana Primeira'])]);
        $this->assertSame(0, DB::table('proposals')->count());

        GeneralSetting::setValue('cc_upload_mandatory_funding', true);
        $this->wizardSession($this->fundingSteps(), ['cc_documents' => [
            'account_holder_0_cc_front' => $this->entry('account_holder', 0, 'front', null, true),
            'account_holder_0_cc_back' => $this->entry('account_holder', 0, 'back', null, true),
        ]]);
        $this->post(route('proposal.funding-emit-post'))->assertStatus(422);
        $this->assertSame(0, DB::table('proposals')->count());
    }

    // ——— Same-slot re-upload ———

    public function test_re_uploading_a_slot_never_deletes_a_foreign_previous_file(): void
    {
        $this->wizardSession($this->insuranceSteps(), ['cc_documents' => [
            'policyholder_0_cc_front' => $this->entry('policyholder', 0, 'front', self::VICTIM),
        ]]);

        $this->post(route('proposal.upload-cc'), [
            'file' => UploadedFile::fake()->image('cc_diana_front.jpg'),
            'titular_type' => 'policyholder',
            'titular_index' => 0,
            'document_type' => 'cc',
            'side' => 'front',
            'titular_token' => CCDocumentController::insuranceTitularToken('proposal.first-insured-person', $this->diana()),
        ])->assertOk();

        $this->assertVictimUntouched();
    }

    public function test_re_uploading_a_slot_deletes_this_sessions_previous_file(): void
    {
        $owned = 'temp/identity-documents/' . self::OWNER . '/earlier.jpg';
        Storage::disk('local')->put($owned, 'earlier');
        $this->wizardSession($this->insuranceSteps(), ['cc_documents' => [
            'policyholder_0_cc_front' => $this->entry('policyholder', 0, 'front', $owned),
        ]]);

        $this->post(route('proposal.upload-cc'), [
            'file' => UploadedFile::fake()->image('cc_diana_front.jpg'),
            'titular_type' => 'policyholder',
            'titular_index' => 0,
            'document_type' => 'cc',
            'side' => 'front',
            'titular_token' => CCDocumentController::insuranceTitularToken('proposal.first-insured-person', $this->diana()),
        ])->assertOk();

        Storage::disk('local')->assertMissing($owned);
        $this->assertCount(1, Storage::disk('local')->allFiles('temp/identity-documents/' . self::OWNER));
    }

    // ——— Important document ———

    private function forgedImportant(): array
    {
        return ['important_document' => [
            'temp_path' => self::VICTIM,
            'original_name' => 'x.pdf',
            'size' => 10,
            'mime_type' => 'application/pdf',
        ]];
    }

    public function test_replacing_the_important_document_never_deletes_a_foreign_file(): void
    {
        $this->wizardSession([], $this->forgedImportant());

        $this->post(route('proposal.upload-important-doc'), [
            'file' => UploadedFile::fake()->create('escritura.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertVictimUntouched();
    }

    public function test_deleting_the_important_document_never_deletes_a_foreign_file(): void
    {
        $this->wizardSession([], $this->forgedImportant());

        $this->delete(route('proposal.delete-important-doc'));

        $this->assertVictimUntouched();
    }

    public function test_persisting_the_important_document_never_copies_a_foreign_file(): void
    {
        $proposal = $this->emittedFundingProposal();

        CCDocumentController::persistImportantDocumentFromSession($proposal, $this->forgedImportant());

        $this->assertVictimUntouched();
    }

    // ——— Important document uploaded before the deploy (no session folder) ———

    private function oldLayoutImportant(): array
    {
        Storage::disk('local')->put('temp/important-documents/x.pdf', '%PDF-1.4 antigo');

        return ['important_document' => [
            'temp_path' => 'temp/important-documents/x.pdf',
            'original_name' => 'Escritura.pdf',
            'size' => 15,
            'mime_type' => 'application/pdf',
        ]];
    }

    public function test_an_important_document_this_session_did_not_upload_is_dropped_with_a_warning(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', false);
        GeneralSetting::setValue('cc_upload_mandatory_funding', false);

        foreach ([
            ['proposal.funding-cc-upload', $this->fundingSteps()],
            ['proposal.insurance-cc-upload', $this->insuranceSteps()],
        ] as [$page, $steps]) {
            $this->wizardSession($steps, $this->oldLayoutImportant());

            $this->get(route($page))
                ->assertOk()
                ->assertInertia(fn ($p) => $p
                    ->where('importantDocument', null)
                    ->where('discardedImportantDocument', true));
            $this->assertArrayNotHasKey('important_document', session('proposal'));
        }
    }

    public function test_submit_never_skips_an_important_document_silently(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', false);
        GeneralSetting::setValue('cc_upload_mandatory_funding', false);

        foreach ([
            ['proposal.funding-emit-post', $this->fundingSteps()],
            ['proposal.insurance-submit', $this->insuranceSteps()],
        ] as [$submit, $steps]) {
            $this->wizardSession($steps, $this->oldLayoutImportant());

            $this->post(route($submit))
                ->assertStatus(422)
                ->assertExactJson(['error' => CCDocumentController::IMPORTANT_DOCUMENT_DISCARDED_MESSAGE]);
            $this->assertSame(0, DB::table('proposals')->count());
        }
    }
}
