<?php

namespace Tests\Feature;

use App\Http\Controllers\CCDocumentController;
use App\Models\AccountHolder;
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
 * LF-1591 — the funding holder's CC follows the holder's position (1.º / 2.º
 * titular), not the exact name + birth date + email typed at upload time:
 * correcting one of them keeps the file. It still moves with the person when
 * the holders change places, and a change too big to tell a correction from
 * another person is asked on the CC page instead of deleting the file.
 * LF-100556's own cases stay in FundingEmissionHolderSwapCcTest.
 */
class FundingEmissionHolderCorrectionCcTest extends TestCase
{
    use RefreshDatabase;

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

        DB::table('business_sectors')->insertOrIgnore(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'financiamentos']);
        DB::table('proposal_statuses')->insert([
            'name' => 'Pendente de validação', 'slug' => 'funding-pending-validation', 'business_sector_id' => 2,
        ]);
        GeneralSetting::setValue('cc_upload_mandatory_funding', true);
    }

    private function holder(string $name, string $email, string $birth = '1980-01-01', string $phone = '910000001'): array
    {
        return ['name' => $name, 'birth_date' => $birth, 'email' => $email, 'phone_number' => $phone];
    }

    private function rita(): array
    {
        return $this->holder('Rita Titular', 'rita@example.invalid');
    }

    private function bruno(): array
    {
        return $this->holder('Bruno Segundo', 'bruno@example.invalid', '1975-07-07', '920000002');
    }

    private function startWizard(bool $secondHolder = false): void
    {
        $steps = [
            'proposal.business-sector' => ['business_sector' => 2],
            'proposal.first-holder' => $this->rita() + ['add_next_holder' => $secondHolder],
        ];
        if ($secondHolder) {
            $steps['proposal.second-holder'] = $this->bruno();
        }
        $steps['proposal.funding-details'] = ['requested_capital' => 100000, 'financing_type' => 'habitacao'];

        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $steps,
            'current_route' => 'proposal.funding-cc-upload',
            'previous_route' => 'proposal.funding-details',
        ]]);
    }

    private function page(): array
    {
        return $this->get(route('proposal.funding-cc-upload'))->assertOk()->viewData('page')['props'];
    }

    private function pageToken(int $index): ?string
    {
        foreach ($this->page()['titulars'] as $titular) {
            if ($titular['index'] === $index) {
                return $titular['token'] ?? null;
            }
        }

        return null;
    }

    private function upload(int $index, string $who): void
    {
        $token = $this->pageToken($index);
        $this->assertNotNull($token, "the page shows no holder {$index}");
        foreach (['front', 'back'] as $side) {
            $this->post(route('proposal.upload-cc'), [
                'file' => UploadedFile::fake()->image("cc_{$who}_{$side}.jpg"),
                'titular_type' => 'account_holder',
                'titular_index' => $index,
                'document_type' => 'cc',
                'side' => $side,
                'titular_token' => $token,
            ])->assertOk()->assertJson(['success' => true]);
        }
    }

    /**
     * LF-1113 (#1451 A) — the insurance wizard now refuses an email without a dot
     * in the domain; the credit wizard keeps the rule it had and accepts it.
     */
    public function test_the_credit_holder_steps_still_accept_an_email_without_a_dot_in_the_domain(): void
    {
        $this->startWizard(true);

        $this->editFirstHolder($this->holder('Rita Titular', 'rita@exemplo'), true);
        $this->editSecondHolder($this->holder('Bruno Segundo', 'bruno@exemplo', '1975-07-07', '920000002'));

        $steps = session('proposal')['steps'];
        $this->assertSame('rita@exemplo', $steps['proposal.first-holder']['email']);
        $this->assertSame('bruno@exemplo', $steps['proposal.second-holder']['email']);
    }

    private function editFirstHolder(array $data, bool $addNext = false): void
    {
        $this->get(route('proposal.first-holder'))->assertOk();
        $this->post(route('proposal.first-holder-post'), $data + ['add_next_holder' => $addNext])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function editSecondHolder(array $data): void
    {
        $this->get(route('proposal.second-holder'))->assertOk();
        $this->post(route('proposal.second-holder-post'), $data)
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function tempFiles(): array
    {
        return Storage::disk('local')->allFiles('temp/identity-documents');
    }

    /** Which upload (by file name) sits in each holder slot on the page. */
    private function shownByIndex(array $props): array
    {
        $shown = [];
        foreach ($props['existingDocuments'] as $doc) {
            $shown[$doc['titular_index']][$doc['side']] = $doc['name'];
        }
        ksort($shown);

        return $shown;
    }

    /** The emitted holder's documents, by holder name => file names. */
    private function filedDocuments(): array
    {
        $filed = [];
        foreach (AccountHolder::query()->orderBy('id')->get() as $holder) {
            $filed[$holder->name] = Document::query()->where('account_holder_id', $holder->id)
                ->orderBy('name')->pluck('name')->all();
        }

        return $filed;
    }

    private function emitOk(): void
    {
        $this->post(route('proposal.funding-emit-post'))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_correcting_the_email_keeps_the_cc(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');

        $this->editFirstHolder($this->holder('Rita Titular', 'rita.certo@example.invalid'));

        $props = $this->page();
        $this->assertSame([0 => ['front' => 'cc_rita_front.jpg', 'back' => 'cc_rita_back.jpg']], $this->shownByIndex($props));
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
        $this->assertCount(2, $this->tempFiles());

        $this->emitOk();
        $this->assertSame(['Rita Titular' => ['cc_rita_back.jpg', 'cc_rita_front.jpg']], $this->filedDocuments());
    }

    public function test_correcting_the_phone_keeps_the_cc(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');

        $this->editFirstHolder($this->holder('Rita Titular', 'rita@example.invalid', '1980-01-01', '939999999'));

        $props = $this->page();
        $this->assertCount(2, $props['existingDocuments']);
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
    }

    public function test_correcting_a_typo_in_the_name_or_the_birth_date_keeps_the_cc(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');

        $this->editFirstHolder($this->holder('Rita Titulard', 'rita@example.invalid'));
        $this->assertCount(2, $this->page()['existingDocuments']);

        // Back to the right name, then the birth date fixed: one field off at a time.
        $this->editFirstHolder($this->holder('Rita Titular', 'rita@example.invalid', '1980-01-10'));
        $props = $this->page();
        $this->assertCount(2, $props['existingDocuments']);
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
    }

    public function test_swapping_the_two_holders_moves_each_cc_with_its_person(): void
    {
        $this->startWizard(secondHolder: true);
        $this->upload(0, 'rita');
        $this->upload(1, 'bruno');

        $this->editFirstHolder($this->bruno(), addNext: true);
        $this->editSecondHolder($this->rita());

        $props = $this->page();
        $this->assertSame([
            0 => ['front' => 'cc_bruno_front.jpg', 'back' => 'cc_bruno_back.jpg'],
            1 => ['front' => 'cc_rita_front.jpg', 'back' => 'cc_rita_back.jpg'],
        ], $this->shownByIndex($props));
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
        $this->assertCount(4, $this->tempFiles());

        $this->emitOk();
        $this->assertSame([
            'Bruno Segundo' => ['cc_bruno_back.jpg', 'cc_bruno_front.jpg'],
            'Rita Titular' => ['cc_rita_back.jpg', 'cc_rita_front.jpg'],
        ], $this->filedDocuments());
    }

    public function test_a_swap_seen_halfway_deletes_nothing_files_nothing_and_ends_with_each_cc_on_its_person(): void
    {
        $this->startWizard(secondHolder: true);
        $this->upload(0, 'rita');
        $this->upload(1, 'bruno');

        // Halfway through the swap both steps name Bruno (the 2nd holder's
        // email may not equal the 1st's, so the 1st changes first). The CC
        // page reloads (another tab) and «Enviar Proposta» is clicked now.
        $this->editFirstHolder($this->bruno(), addNext: true);
        $props = $this->page();
        $this->assertSame([], $props['existingDocuments']);
        $this->assertSame([], $props['discardedIdentityDocuments'], 'Rita\'s file went while the holders were the same person');
        $this->assertTrue($props['duplicatedHolders']);
        $this->assertCount(4, $this->tempFiles());
        $this->post(route('proposal.funding-emit-post'))
            ->assertStatus(422)
            ->assertExactJson(['error' => CCDocumentController::DUPLICATED_HOLDERS_MESSAGE]);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertCount(4, $this->tempFiles());

        $this->editSecondHolder($this->rita());

        $props = $this->page();
        $this->assertSame([
            0 => ['front' => 'cc_bruno_front.jpg', 'back' => 'cc_bruno_back.jpg'],
            1 => ['front' => 'cc_rita_front.jpg', 'back' => 'cc_rita_back.jpg'],
        ], $this->shownByIndex($props));
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertFalse($props['duplicatedHolders']);
        $this->assertCount(4, $this->tempFiles());

        $this->emitOk();
        $this->assertSame([
            'Bruno Segundo' => ['cc_bruno_back.jpg', 'cc_bruno_front.jpg'],
            'Rita Titular' => ['cc_rita_back.jpg', 'cc_rita_front.jpg'],
        ], $this->filedDocuments());
    }

    public function test_removing_the_first_holder_moves_the_second_ones_cc_up_and_drops_hers(): void
    {
        $this->startWizard(secondHolder: true);
        $this->upload(0, 'rita');
        $this->upload(1, 'bruno');

        // Rita leaves: Bruno is typed into the first step, no second holder.
        $this->editFirstHolder($this->bruno(), addNext: false);

        $props = $this->page();
        $this->assertSame([0 => ['front' => 'cc_bruno_front.jpg', 'back' => 'cc_bruno_back.jpg']], $this->shownByIndex($props));
        $this->assertSame(['Rita Titular'], $props['discardedIdentityDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
        $this->assertCount(2, $this->tempFiles(), 'Rita\'s temp copies were left on disk');

        $this->emitOk();
        $this->assertSame(['Bruno Segundo' => ['cc_bruno_back.jpg', 'cc_bruno_front.jpg']], $this->filedDocuments());
    }

    public function test_a_holder_who_moved_up_takes_the_step_even_when_close_to_the_one_who_left(): void
    {
        $this->startWizard(secondHolder: true);
        // Same birth date as Rita: only name and email tell them apart.
        $this->editSecondHolder($this->holder('Bruno Segundo', 'bruno@example.invalid'));
        // Rita hands in a passport: no slot of Bruno's CC to collide with.
        $this->post(route('proposal.upload-cc'), [
            'file' => UploadedFile::fake()->image('passport_rita.jpg'),
            'titular_type' => 'account_holder',
            'titular_index' => 0,
            'document_type' => 'passport',
            'side' => 'single',
            'titular_token' => $this->pageToken(0),
        ])->assertOk();
        $this->upload(1, 'bruno');

        $this->editFirstHolder($this->holder('Bruno Segundo', 'bruno@example.invalid'), addNext: false);

        $props = $this->page();
        $this->assertSame([0 => ['front' => 'cc_bruno_front.jpg', 'back' => 'cc_bruno_back.jpg']], $this->shownByIndex($props));
        $this->assertSame(['Rita Titular'], $props['discardedIdentityDocuments'], 'Rita\'s file was asked about instead of dropped');
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
        $this->assertCount(2, $this->tempFiles());
    }

    public function test_removing_the_first_holder_with_a_typo_never_gives_the_second_her_cc(): void
    {
        $this->startWizard(secondHolder: true);
        $this->upload(0, 'rita');
        $this->upload(1, 'bruno');

        // Bruno typed into the first step with a typo in his email: his own
        // file cannot be told to be his, and Rita's is not his either.
        $this->editFirstHolder($this->holder('Bruno Segundo', 'bruno.x@example.invalid', '1975-07-07'), addNext: false);

        $props = $this->page();
        $this->assertSame([], $props['existingDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
        $this->assertEqualsCanonicalizing(['Rita Titular', 'Bruno Segundo'], $props['discardedIdentityDocuments']);
        $this->assertSame([], $this->tempFiles());
    }

    public function test_a_change_too_big_to_call_a_correction_is_asked_and_nothing_is_deleted(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');

        // Name and email both changed, birth date the same: a correction or someone else?
        $this->editFirstHolder($this->holder('Rita Sousa', 'rsousa@example.invalid'));

        $props = $this->page();
        $this->assertSame([], $props['existingDocuments'], 'an unconfirmed file is shown as uploaded');
        $this->assertSame([], $props['discardedIdentityDocuments']);
        $this->assertSame([[
            'titular_index' => 0,
            'uploaded_for' => 'Rita Titular',
            'now' => 'Rita Sousa',
            'token' => $this->pageToken(0),
        ]], $props['unconfirmedIdentityDocuments']);
        $this->assertCount(2, $this->tempFiles(), 'the file went before anyone was asked');

        $this->post(route('proposal.funding-emit-post'))
            ->assertStatus(422)
            ->assertExactJson(['error' => CCDocumentController::unconfirmedIdentityDocumentsMessage(['Rita Titular'])]);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertCount(2, $this->tempFiles());
    }

    public function test_keeping_an_unconfirmed_cc_files_it_on_the_holder(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');
        $this->editFirstHolder($this->holder('Rita Sousa', 'rsousa@example.invalid'));

        $this->post(route('proposal.funding-cc-confirm'), [
            'titular_index' => 0, 'titular_token' => $this->pageToken(0), 'keep' => true,
        ])->assertOk()->assertJson(['success' => true]);

        $props = $this->page();
        $this->assertCount(2, $props['existingDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);

        $this->emitOk();
        $this->assertSame(['Rita Sousa' => ['cc_rita_back.jpg', 'cc_rita_front.jpg']], $this->filedDocuments());
    }

    public function test_refusing_an_unconfirmed_cc_deletes_it(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');
        $this->editFirstHolder($this->holder('Rita Sousa', 'rsousa@example.invalid'));

        $this->post(route('proposal.funding-cc-confirm'), [
            'titular_index' => 0, 'titular_token' => $this->pageToken(0), 'keep' => false,
        ])->assertOk()->assertJson(['success' => true]);

        $props = $this->page();
        $this->assertSame([], $props['existingDocuments']);
        $this->assertSame([], $props['unconfirmedIdentityDocuments']);
        $this->assertSame([], $this->tempFiles());
        $this->assertSame([], session('proposal.cc_documents'));
    }

    public function test_the_answer_from_a_page_that_showed_someone_else_is_refused(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');
        $this->editFirstHolder($this->holder('Rita Sousa', 'rsousa@example.invalid'));
        $token = $this->pageToken(0);
        $this->editFirstHolder($this->holder('Outra Pessoa', 'outra@example.invalid', '1999-09-09')); // another tab

        $this->post(route('proposal.funding-cc-confirm'), [
            'titular_index' => 0, 'titular_token' => $token, 'keep' => true,
        ])->assertStatus(409);

        $this->assertSame([], $this->page()['existingDocuments']);
    }

    public function test_corrections_add_up_against_the_upload_not_the_last_edit(): void
    {
        $this->startWizard();
        $this->upload(0, 'rita');

        $this->editFirstHolder($this->holder('Rita Titular', 'rita.certo@example.invalid'));
        $this->assertCount(2, $this->page()['existingDocuments']);

        // A second field changed later: two fields off the person the file was
        // uploaded for, so it is asked, not kept silently.
        $this->editFirstHolder($this->holder('Rita Sousa', 'rita.certo@example.invalid'));
        $props = $this->page();
        $this->assertSame([], $props['existingDocuments']);
        $this->assertCount(1, $props['unconfirmedIdentityDocuments']);
    }
}
