<?php

namespace Tests\Feature;

use App\Http\Controllers\CCDocumentController;
use App\Models\Document;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100554 hotfix — the emission wizard deletes and copies the temp_path it
 * finds in the session, and «restaurar rascunho» used to copy the browser's
 * draft into the session as it came. A forged temp_path then let any user
 * delete (delete-cc) or copy into their own process (submit) any file under
 * storage/app, other clients' identity documents included.
 */
class EmissionDraftRestoreFilePathTest extends TestCase
{
    use RefreshDatabase;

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
            'slug' => 'vida-pleno-lf100554h',
            'rv_code' => 'RV04',
        ]);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);

        GeneralSetting::setValue('cc_upload_mandatory', false);
        GeneralSetting::setValue('cc_upload_mandatory_funding', false);

        Storage::disk('local')->put(self::VICTIM, 'another client\'s document');
    }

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

    private function insuranceSteps(): array
    {
        return [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => true],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '400000002'),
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

    private function ccEntry(string $type, int $index, string $side, string $path): array
    {
        return [
            'temp_path' => $path,
            'original_name' => "forged_{$side}.pdf",
            'size' => 10,
            'mime_type' => 'application/pdf',
            'titular_type' => $type,
            'titular_index' => $index,
            'document_type' => 'cc',
            'side' => $side,
            'is_mock' => false,
        ];
    }

    private function forgedPaths(): array
    {
        return [
            self::VICTIM,
            'temp/identity-documents/../../' . self::VICTIM,
            Storage::disk('local')->path(self::VICTIM),
        ];
    }

    private function restore(array $draft): void
    {
        // The wizard is open (EnsureProposalSessionExists), the draft comes in.
        // LF-324: a local draft is imported into the account, then restored by id.
        $id = $this->actingAs($this->consultant)
            ->withSession(['proposal' => ['steps' => []]])
            ->postJson(route('proposal.drafts.import'), ['draft_data' => $draft])
            ->assertOk()
            ->json('id');
        $this->post(route('proposal.restore-draft', $id))
            ->assertRedirect();
        $this->assertArrayHasKey('steps', session('proposal'), 'the draft was not restored');
    }

    /** The token the CC page renders for policyholder/0 (LF-100561: delete checks it too). */
    private function policyholderToken(): string
    {
        $steps = $this->insuranceSteps();
        $step = CCDocumentController::insuranceTitularStep('policyholder', 0, $steps);

        return CCDocumentController::insuranceTitularToken($step, $steps[$step]);
    }

    private function assertVictimUntouched(): void
    {
        Storage::disk('local')->assertExists(self::VICTIM);
        $this->assertSame(0, Document::query()->count(), 'a forged path was copied into a process');
    }

    public function test_a_restored_draft_brings_no_file_paths_into_the_session(): void
    {
        $this->restore([
            'steps' => $this->insuranceSteps(),
            'cc_documents' => ['policyholder_0_cc_front' => $this->ccEntry('policyholder', 0, 'front', self::VICTIM)],
            'important_document' => ['temp_path' => self::VICTIM, 'original_name' => 'x.pdf'],
            'something_else' => ['nested' => ['temp_path' => self::VICTIM]],
        ]);

        $proposal = session('proposal');
        $this->assertArrayNotHasKey('cc_documents', $proposal);
        $this->assertArrayNotHasKey('important_document', $proposal);
        $this->assertArrayNotHasKey('temp_path', $proposal['something_else']['nested']);
        $this->assertSame($this->insuranceSteps(), $proposal['steps']);
    }

    public function test_delete_cc_after_a_forged_draft_deletes_nothing(): void
    {
        foreach ($this->forgedPaths() as $forged) {
            $this->restore([
                'steps' => $this->insuranceSteps(),
                'cc_documents' => ['policyholder_0_cc_front' => $this->ccEntry('policyholder', 0, 'front', $forged)],
            ]);

            $this->delete(route('proposal.delete-cc'), [
                'titular_type' => 'policyholder',
                'titular_index' => 0,
                'document_type' => 'cc',
                'side' => 'front',
                'titular_token' => $this->policyholderToken(),
            ])->assertOk();

            $this->assertVictimUntouched();
        }
    }

    public function test_insurance_submit_after_a_forged_draft_copies_and_deletes_nothing(): void
    {
        $this->restore([
            'steps' => $this->insuranceSteps(),
            'cc_documents' => ['policyholder_0_cc_front' => $this->ccEntry('policyholder', 0, 'front', self::VICTIM)],
            'important_document' => ['temp_path' => self::VICTIM, 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf'],
        ]);

        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('proposals')->count(), 'the proposal was not created');
        $this->assertVictimUntouched();
    }

    public function test_funding_submit_after_a_forged_draft_copies_and_deletes_nothing(): void
    {
        $this->restore([
            'steps' => $this->fundingSteps(),
            'cc_documents' => ['account_holder_0_cc_front' => $this->ccEntry('account_holder', 0, 'front', self::VICTIM)],
            'important_document' => ['temp_path' => self::VICTIM, 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf'],
        ]);

        $this->post(route('proposal.funding-emit-post'))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('proposals')->count(), 'the proposal was not created');
        $this->assertVictimUntouched();
    }

    /** Defence in depth: a forged path that reached the session another way. */
    public function test_delete_and_submit_refuse_a_path_outside_the_wizard_temp_folder(): void
    {
        foreach ($this->forgedPaths() as $forged) {
            $this->actingAs($this->consultant)->withSession(['proposal' => [
                'steps' => $this->insuranceSteps(),
                'cc_documents' => ['policyholder_0_cc_front' => $this->ccEntry('policyholder', 0, 'front', $forged)],
            ]]);
            $this->delete(route('proposal.delete-cc'), [
                'titular_type' => 'policyholder',
                'titular_index' => 0,
                'document_type' => 'cc',
                'side' => 'front',
                'titular_token' => $this->policyholderToken(),
            ])->assertOk();
            $this->assertVictimUntouched();
        }

        $this->withSession(['proposal' => [
            'steps' => $this->insuranceSteps(),
            'cc_documents' => [
                'policyholder_0_cc_front' => $this->ccEntry('policyholder', 0, 'front', 'temp/identity-documents/../../' . self::VICTIM),
                'policyholder_0_cc_back' => $this->ccEntry('policyholder', 0, 'back', self::VICTIM),
            ],
            'important_document' => ['temp_path' => 'temp/important-documents/../../' . self::VICTIM, 'original_name' => 'x.pdf'],
        ]]);
        // Since LF-100554 (#743) the submit refuses files this session did not
        // upload instead of skipping them.
        $this->post(route('proposal.insurance-submit'))->assertStatus(422);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertVictimUntouched();

        $this->withSession(['proposal' => [
            'steps' => $this->fundingSteps(),
            'cc_documents' => ['account_holder_0_cc_front' => $this->ccEntry('account_holder', 0, 'front', self::VICTIM)],
            'important_document' => ['temp_path' => self::VICTIM, 'original_name' => 'x.pdf'],
        ]]);
        $this->post(route('proposal.funding-emit-post'))->assertStatus(422);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertVictimUntouched();
    }

    public function test_replacing_the_important_document_never_deletes_a_path_outside_its_folder(): void
    {
        foreach ($this->forgedPaths() as $forged) {
            $this->actingAs($this->consultant)->withSession(['proposal' => [
                'steps' => [],
                'important_document' => ['temp_path' => $forged, 'original_name' => 'x.pdf'],
            ]]);

            $this->post(route('proposal.upload-important-doc'), [
                'file' => UploadedFile::fake()->create('escritura.pdf', 20, 'application/pdf'),
            ])->assertSessionHasNoErrors();

            $this->assertVictimUntouched();
        }
    }

    public function test_deleting_the_important_document_never_deletes_a_path_outside_its_folder(): void
    {
        foreach ($this->forgedPaths() as $forged) {
            $this->actingAs($this->consultant)->withSession(['proposal' => [
                'steps' => [],
                'important_document' => ['temp_path' => $forged, 'original_name' => 'x.pdf'],
            ]]);

            $this->delete(route('proposal.delete-important-doc'));

            $this->assertVictimUntouched();
        }
    }
}
