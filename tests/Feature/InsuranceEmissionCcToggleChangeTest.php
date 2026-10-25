<?php

namespace Tests\Feature;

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

    /** Front and back of a CC, through the real upload endpoint. */
    private function upload(string $type, int $index, string $who): void
    {
        foreach (['front', 'back'] as $side) {
            $this->post(route('proposal.upload-cc'), [
                'file' => UploadedFile::fake()->image("cc_{$who}_{$side}.jpg"),
                'titular_type' => $type,
                'titular_index' => $index,
                'document_type' => 'cc',
                'side' => $side,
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
}
