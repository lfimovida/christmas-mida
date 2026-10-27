<?php

namespace Tests\Feature;

use App\Http\Controllers\CCDocumentController;
use App\Models\Document;
use App\Models\GeneralSetting;
use App\Models\InsuredPerson;
use App\Models\Policyholder;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100554 — the identity documents uploaded in the insurance wizard are
 * keyed by slot ("policyholder_0", "insured_person_1", …), and the slot of a
 * person depends on «o tomador é a primeira pessoa segura». Flipping that
 * answer after the upload used to file the separate policyholder's CC on the
 * first insured person (now the policyholder), and drop hers without a word.
 *
 * Each file now remembers the step and the identity it was uploaded for: it
 * follows that person to its new slot, or is discarded (temp file deleted,
 * the user told) when that person is no longer a titular or was changed.
 */
class InsuranceEmissionCcToggleChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('private');

        Role::findOrCreate('Consultant', 'web');
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        DB::table('business_sectors')->insertOrIgnore(['id' => 1, 'name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('proposal_statuses')->insert([
            'name' => 'Pendente de validação',
            'slug' => 'insurance-pending-validation',
            'business_sector_id' => 1,
        ]);
        DB::table('insurance_types')->insertOrIgnore([
            'id' => 4,
            'business_sector_id' => 1,
            'name' => 'Seguro de Vida Pleno',
            'slug' => 'vida-pleno-lf100554',
            'rv_code' => 'RV04',
        ]);
        DB::table('genders')->insertOrIgnore(['id' => 1, 'name' => 'Feminino']);
        DB::table('family_relationships')->insertOrIgnore(['id' => 1, 'name' => 'O próprio', 'rv_code' => 'P']);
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

    /** Tiago is filled in as a separate policyholder; Diana and Eduardo are insured. */
    private function steps(bool $firstInsured): array
    {
        return [
            'proposal.business-sector' => ['business_sector' => 1],
            'proposal.insurance-type' => ['insurance' => 4],
            'proposal.policyholder-question' => ['is_first_insured' => $firstInsured],
            'proposal.policyholder' => $this->person('Tiago Tomador', '300000001') + ['entity_type' => 'singular'],
            'proposal.first-insured-person' => $this->person('Diana Primeira', '300000002'),
            'proposal.second-insured-person' => $this->person('Eduardo Segundo', '300000003'),
            'proposal.full-life-insurance-step-1' => [
                'iban' => 'PT50000000000000000000000',
                'payment_splitting' => 1,
                'start_date' => '2026-11-01',
                'insured_amount' => 50000,
                'selected_coverages' => [],
            ],
        ];
    }

    private function startWizard(bool $firstInsured): void
    {
        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $this->steps($firstInsured),
            'current_route' => 'proposal.insurance-cc-upload',
            'previous_route' => 'proposal.full-life-insurance-step-1',
        ]]);
    }

    /** The token the CC upload page renders for a slot (the page reconciles first). */
    private function pageToken(string $type, int $index): ?string
    {
        $titulars = $this->get(route('proposal.insurance-cc-upload'))->assertOk()
            ->viewData('page')['props']['titulars'];
        foreach ($titulars as $titular) {
            if ($titular['type'] === $type && $titular['index'] === $index) {
                return $titular['token'];
            }
        }

        return null;
    }

    /** Front and back of a CC, through the real upload endpoint, as the page sends them. */
    private function upload(string $type, int $index, string $who, ?string $token = null): void
    {
        $token ??= $this->pageToken($type, $index);
        $this->assertNotNull($token, "the page shows no {$type}/{$index}");
        foreach (['front', 'back'] as $side) {
            $this->post(route('proposal.upload-cc'), [
                'file' => UploadedFile::fake()->image("cc_{$who}_{$side}.jpg"),
                'titular_type' => $type,
                'titular_index' => $index,
                'document_type' => 'cc',
                'side' => $side,
                'titular_token' => $token,
            ])->assertOk()->assertJson(['success' => true]);
        }
    }

    /**
     * Back to «o tomador é a primeira pessoa segura», answer it, and fill the
     * people in again: opening that page drops every later step
     * (CleanProposalSteps), the uploaded files stay in the session.
     */
    private function answerToggle(bool $firstInsured): void
    {
        $this->get(route('proposal.policyholder-question'))->assertOk();
        $this->assertSame(
            ['proposal.business-sector', 'proposal.insurance-type', 'proposal.policyholder-question'],
            array_keys(session('proposal')['steps']),
        );
        $this->post(route('proposal.policyholder-question-post'), ['is_first_insured' => $firstInsured ? 1 : 0])
            ->assertRedirect();

        $refilled = $this->steps($firstInsured);
        if ($firstInsured) {
            unset($refilled['proposal.policyholder']);
        }
        $proposal = session('proposal');
        $proposal['steps'] += $refilled;
        $this->withSession(['proposal' => $proposal]);
    }

    private function submit(): void
    {
        $this->post(route('proposal.insurance-submit'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('proposals')->count(), 'the proposal was not created');
    }

    /** @return array<string, list<string>> "kind:person" => the files filed on it */
    private function filedDocuments(): array
    {
        $byPerson = [];
        foreach (Document::query()->whereNotNull('identity_document_type')->orderBy('name')->get() as $doc) {
            $owner = $doc->insured_person_id
                ? InsuredPerson::withoutGlobalScopes()->find($doc->insured_person_id)
                : Policyholder::find($doc->policyholder_id);
            $kind = $doc->insured_person_id ? 'insured' : 'policyholder';
            $byPerson["{$kind}:{$owner?->name}"][] = $doc->name;
        }
        ksort($byPerson);

        return $byPerson;
    }

    private function tempFiles(): array
    {
        return Storage::disk('local')->allFiles('temp/identity-documents');
    }

    private const OWNER = 'Lf100554OwnerOwnerOwnerOwnerOwnerOwner00';

    /** A wizard session whose temp folder id is known, with these CC entries. */
    private function startWizardWith(bool $firstInsured, array $ccDocuments): void
    {
        $this->actingAs($this->consultant)->withSession([
            'emission_temp_owner' => self::OWNER,
            'proposal' => [
                'steps' => $this->steps($firstInsured),
                'cc_documents' => $ccDocuments,
                'current_route' => 'proposal.insurance-cc-upload',
                'previous_route' => 'proposal.full-life-insurance-step-1',
            ],
        ]);
    }

    /** A session entry for "{type}_{index}_cc_{side}", optionally stamped with its person. */
    private function entry(string $type, int $index, string $side, string $tempPath, ?string $step, ?string $name = null): array
    {
        $entry = [
            'temp_path' => $tempPath,
            'original_name' => basename($tempPath),
            'size' => 10,
            'mime_type' => 'image/jpeg',
            'titular_type' => $type,
            'titular_index' => $index,
            'document_type' => 'cc',
            'side' => $side,
            'is_mock' => false,
        ];
        if ($step !== null) {
            $entry += [
                'titular_step' => $step,
                'titular_fingerprint' => CCDocumentController::insuranceTitularToken($step, $this->steps(false)[$step]),
                'titular_name' => $name,
            ];
        }

        return $entry;
    }

    /** A file the wizard must never touch, and paths that try to reach it. */
    private function victimPaths(): array
    {
        Storage::disk('local')->put('private/proposals/x.pdf', 'someone else\'s document');

        return [
            'private/proposals/x.pdf',
            'temp/identity-documents/' . self::OWNER . '/../../../private/proposals/x.pdf',
            'temp/identity-documents/../private/proposals/x.pdf',
        ];
    }

    public function test_turning_the_toggle_on_files_dianas_cc_on_her_and_discards_tiagos(): void
    {
        $this->startWizard(false);
        $this->upload('policyholder', 0, 'tiago');
        $this->upload('insured_person', 0, 'diana');
        $this->upload('insured_person', 1, 'eduardo');
        $this->assertCount(6, $this->tempFiles());

        $this->answerToggle(true);

        // The upload page says what was dropped and shows Diana's files on her
        // new slot (the policyholder), not Tiago's.
        $this->get(route('proposal.insurance-cc-upload'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('titulars.0.type', 'policyholder')
                ->where('titulars.0.name', 'Diana Primeira')
                ->where('titulars.0.existingFront.name', 'cc_diana_front.jpg')
                ->where('titulars.0.existingBack.name', 'cc_diana_back.jpg')
                ->where('titulars.1.existingFront.name', 'cc_eduardo_front.jpg')
                ->where('discardedIdentityDocuments', ['Tiago Tomador']));

        // Tiago's temp files are gone, not orphaned.
        $this->assertCount(4, $this->tempFiles());

        $this->submit();

        $this->assertSame([
            'insured:Eduardo Segundo' => ['cc_eduardo_back.jpg', 'cc_eduardo_front.jpg'],
            'policyholder:Diana Primeira' => ['cc_diana_back.jpg', 'cc_diana_front.jpg'],
        ], $this->filedDocuments());
        $this->assertSame([], $this->tempFiles());
    }

    public function test_turning_the_toggle_off_files_dianas_cc_on_her_as_insured_not_on_tiago(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', false);

        $this->startWizard(true);
        $this->upload('policyholder', 0, 'diana');
        $this->upload('insured_person', 1, 'eduardo');

        $this->answerToggle(false);
        $this->submit();

        $this->assertSame([
            'insured:Diana Primeira' => ['cc_diana_back.jpg', 'cc_diana_front.jpg'],
            'insured:Eduardo Segundo' => ['cc_eduardo_back.jpg', 'cc_eduardo_front.jpg'],
        ], $this->filedDocuments());
        $this->assertSame([], $this->tempFiles());
    }

    public function test_turning_the_toggle_off_with_mandatory_cc_asks_for_tiagos_document(): void
    {
        $this->startWizard(true);
        $this->upload('policyholder', 0, 'diana');
        $this->upload('insured_person', 1, 'eduardo');

        $this->answerToggle(false);

        $this->post(route('proposal.insurance-submit'))
            ->assertStatus(422)
            ->assertExactJson(['error' => 'Documentos de identificação em falta: Frente do documento de Tiago Tomador, Verso do documento de Tiago Tomador.']);
        $this->assertSame(0, DB::table('proposals')->count());
    }

    public function test_a_person_replaced_in_the_same_step_loses_the_old_cc(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', false);

        $this->startWizard(false);
        $this->upload('policyholder', 0, 'tiago');
        $this->upload('insured_person', 0, 'diana');

        // Back to the first insured person's step, and someone else is filled in.
        $proposal = session('proposal');
        $proposal['steps']['proposal.first-insured-person'] = $this->person('Filipa Outra', '300000009');
        $this->withSession(['proposal' => $proposal]);

        $this->get(route('proposal.insurance-cc-upload'))
            ->assertInertia(fn ($page) => $page
                ->where('titulars.1.name', 'Filipa Outra')
                ->where('titulars.1.existingFront', null)
                ->where('discardedIdentityDocuments', ['Diana Primeira']));

        $this->submit();

        $this->assertSame([
            'policyholder:Tiago Tomador' => ['cc_tiago_back.jpg', 'cc_tiago_front.jpg'],
        ], $this->filedDocuments());
        $this->assertSame([], $this->tempFiles());
    }

    public function test_nothing_changes_when_the_people_stay_put(): void
    {
        $this->startWizard(false);
        $this->upload('policyholder', 0, 'tiago');
        $this->upload('insured_person', 0, 'diana');
        $this->upload('insured_person', 1, 'eduardo');

        $this->answerToggle(false);

        $this->get(route('proposal.insurance-cc-upload'))
            ->assertInertia(fn ($page) => $page->where('discardedIdentityDocuments', []));

        $this->submit();

        $this->assertSame([
            'insured:Diana Primeira' => ['cc_diana_back.jpg', 'cc_diana_front.jpg'],
            'insured:Eduardo Segundo' => ['cc_eduardo_back.jpg', 'cc_eduardo_front.jpg'],
            'policyholder:Tiago Tomador' => ['cc_tiago_back.jpg', 'cc_tiago_front.jpg'],
        ], $this->filedDocuments());
    }

    public function test_forged_temp_path_is_never_deleted_by_the_delete_endpoint(): void
    {
        foreach ($this->victimPaths() as $forged) {
            $this->startWizardWith(false, [
                'insured_person_0_cc_front' => $this->entry('insured_person', 0, 'front', $forged, 'proposal.first-insured-person', 'Diana Primeira'),
            ]);

            $this->delete(route('proposal.delete-cc'), [
                'titular_type' => 'insured_person',
                'titular_index' => 0,
                'document_type' => 'cc',
                'side' => 'front',
                'titular_token' => CCDocumentController::insuranceTitularToken('proposal.first-insured-person', $this->steps(false)['proposal.first-insured-person']),
            ])->assertOk();

            Storage::disk('local')->assertExists('private/proposals/x.pdf');
        }
    }

    public function test_forged_temp_path_is_discarded_by_the_page_without_touching_the_file(): void
    {
        foreach ($this->victimPaths() as $forged) {
            $this->startWizardWith(false, [
                'insured_person_0_cc_front' => $this->entry('insured_person', 0, 'front', $forged, 'proposal.first-insured-person', 'Diana Primeira'),
            ]);

            $this->get(route('proposal.insurance-cc-upload'))
                ->assertInertia(fn ($page) => $page
                    ->where('titulars.1.existingFront', null)
                    ->where('discardedIdentityDocuments', ['Diana Primeira']));

            Storage::disk('local')->assertExists('private/proposals/x.pdf');
            $this->assertSame([], session('proposal')['cc_documents']);
        }
    }

    public function test_forged_temp_path_is_neither_copied_nor_deleted_on_submit(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', false);

        foreach ($this->victimPaths() as $forged) {
            $this->startWizardWith(false, [
                'insured_person_0_cc_front' => $this->entry('insured_person', 0, 'front', $forged, 'proposal.first-insured-person', 'Diana Primeira'),
            ]);

            $this->post(route('proposal.insurance-submit'))->assertStatus(422);

            Storage::disk('local')->assertExists('private/proposals/x.pdf');
            $this->assertSame(0, DB::table('proposals')->count());
            $this->assertSame(0, Document::query()->count());
        }
    }

    public function test_submit_refuses_a_document_of_someone_no_longer_in_its_slot_without_visiting_the_page(): void
    {
        GeneralSetting::setValue('cc_upload_mandatory', false);
        $owned = 'temp/identity-documents/' . self::OWNER . '/tiago_front.jpg';
        Storage::disk('local')->put($owned, 'tiago');

        // Tiago's file, uploaded while he was the separate policyholder; the
        // session now says the first insured person is the policyholder.
        $this->startWizardWith(true, [
            'policyholder_0_cc_front' => $this->entry('policyholder', 0, 'front', $owned, 'proposal.policyholder', 'Tiago Tomador'),
        ]);

        $this->post(route('proposal.insurance-submit'))
            ->assertStatus(422)
            ->assertExactJson(['error' => CCDocumentController::discardedIdentityDocumentsMessage(['Tiago Tomador'])]);

        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertSame(0, Document::query()->count());
        Storage::disk('local')->assertMissing($owned);
    }

    public function test_an_old_format_entry_without_its_person_is_discarded(): void
    {
        $owned = 'temp/identity-documents/' . self::OWNER . '/old_front.jpg';
        Storage::disk('local')->put($owned, 'old');

        // e.g. a localStorage draft saved before LF-100554 and restored later.
        $this->startWizardWith(false, [
            'policyholder_0_cc_front' => $this->entry('policyholder', 0, 'front', $owned, null),
        ]);

        $this->get(route('proposal.insurance-cc-upload'))
            ->assertInertia(fn ($page) => $page
                ->where('titulars.0.existingFront', null)
                ->where('discardedIdentityDocuments', ['Tomador']));

        Storage::disk('local')->assertMissing($owned);
        $this->assertSame([], session('proposal')['cc_documents']);
    }

    public function test_an_upload_from_a_page_left_open_while_the_people_changed_is_refused(): void
    {
        $this->startWizard(false);
        $tiagosToken = $this->pageToken('policyholder', 0);

        // Another tab turns the option on: policyholder/0 is Diana now.
        $this->answerToggle(true);

        $this->post(route('proposal.upload-cc'), [
            'file' => UploadedFile::fake()->image('cc_tiago_front.jpg'),
            'titular_type' => 'policyholder',
            'titular_index' => 0,
            'document_type' => 'cc',
            'side' => 'front',
            'titular_token' => $tiagosToken,
        ])->assertStatus(409)->assertJson([
            'success' => false,
            'message' => 'A página está desatualizada: as pessoas da proposta mudaram. Recarregue a página e carregue o documento de novo.',
        ]);

        $this->assertSame([], session('proposal')['cc_documents'] ?? []);
        $this->assertSame([], $this->tempFiles());

        // Without a token at all, too.
        $this->post(route('proposal.upload-cc'), [
            'file' => UploadedFile::fake()->image('cc_x_front.jpg'),
            'titular_type' => 'policyholder',
            'titular_index' => 0,
            'document_type' => 'cc',
            'side' => 'front',
        ])->assertStatus(409);
        $this->assertSame([], $this->tempFiles());
    }

    /**
     * LF-100561 — the same stale page, «Remover ficheiro» on Tiago's card:
     * policyholder/0 is Diana now, so the delete must not remove her file.
     */
    public function test_a_delete_from_a_page_left_open_while_the_people_changed_is_refused(): void
    {
        $this->startWizard(false);
        $tiagosToken = $this->pageToken('policyholder', 0);
        $this->upload('insured_person', 0, 'diana');

        // Another tab turns the option on; its CC page files Diana's CC as policyholder/0.
        $this->answerToggle(true);
        $dianasToken = $this->pageToken('policyholder', 0);
        $dianasFront = session('proposal')['cc_documents']['policyholder_0_cc_front']['temp_path'];

        $delete = fn (?string $token) => $this->delete(route('proposal.delete-cc'), array_filter([
            'titular_type' => 'policyholder',
            'titular_index' => 0,
            'document_type' => 'cc',
            'side' => 'front',
            'titular_token' => $token,
        ], fn ($value) => $value !== null));

        foreach ([$tiagosToken, null] as $staleToken) {
            $delete($staleToken)->assertStatus(409)->assertJson([
                'success' => false,
                'message' => 'A página está desatualizada: as pessoas da proposta mudaram. Recarregue a página antes de remover o documento.',
            ]);
            $this->assertArrayHasKey('policyholder_0_cc_front', session('proposal')['cc_documents']);
            Storage::disk('local')->assertExists($dianasFront);
        }

        // The page that shows Diana removes it.
        $delete($dianasToken)->assertOk()->assertJson(['success' => true]);
        $this->assertArrayNotHasKey('policyholder_0_cc_front', session('proposal')['cc_documents']);
        Storage::disk('local')->assertMissing($dianasFront);
    }

    /**
     * LF-100561 — returning to an insured person and pressing «Seguinte»
     * wiped the product step (IBAN, splitting, plan…) even with nothing
     * changed. Only the insured people this person no longer adds go.
     */
    public function test_saving_an_insured_person_again_keeps_the_product_step(): void
    {
        $this->startWizard(false);
        $product = $this->steps(false)['proposal.full-life-insurance-step-1'];

        // The last insured person, saved again unchanged.
        $this->get(route('proposal.second-insured-person'))->assertOk();
        $this->post(route('proposal.second-insured-person-post'), $this->insuredForm('Eduardo Segundo', '300000003'))
            ->assertRedirect(route('proposal.full-life-insurance-step-1'));
        $steps = session('proposal')['steps'];
        $this->assertSame($product, $steps['proposal.full-life-insurance-step-1'] ?? null, 'the product step was wiped');
        $this->assertArrayHasKey('proposal.second-insured-person', $steps);

        // The first one now answers «Não» to a second insured person.
        $this->get(route('proposal.first-insured-person'))->assertOk();
        $this->post(route('proposal.first-insured-person-post'), $this->insuredForm('Diana Primeira', '300000002'))
            ->assertRedirect(route('proposal.full-life-insurance-step-1'));
        $steps = session('proposal')['steps'];
        $this->assertArrayNotHasKey('proposal.second-insured-person', $steps, 'the insured person no longer added stays');
        $this->assertSame($product, $steps['proposal.full-life-insurance-step-1'] ?? null, 'the product step was wiped');
        $this->assertArrayHasKey('proposal.policyholder', $steps);
    }

    /** An insured person's form as the step page sends it, answering «Não» to one more. */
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
}
