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
 * LF-100556 — in the funding wizard the identity documents are keyed by slot
 * ("account_holder_0_…"). Replacing the holder of a step after the upload
 * used to leave the previous person's CC in that slot, and the submit filed
 * it on the new person. Each upload now remembers who it was for (step +
 * name/birth date/email fingerprint, the funding counterpart of #743): a file
 * whose person is no longer in its step is discarded with a warning, and the
 * submit refuses while it is missing.
 */
class FundingEmissionHolderSwapCcTest extends TestCase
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

    private function sofia(): array
    {
        return $this->holder('Sofia Outra', 'sofia@example.invalid', '1990-05-05');
    }

    private function startWizard(bool $secondHolder = false): void
    {
        $steps = [
            'proposal.business-sector' => ['business_sector' => 2],
            'proposal.first-holder' => $this->rita() + ['add_next_holder' => $secondHolder],
        ];
        if ($secondHolder) {
            $steps['proposal.second-holder'] = $this->holder('Bruno Segundo', 'bruno@example.invalid') + ['add_next_holder' => false];
        }
        $steps['proposal.funding-details'] = ['requested_capital' => 100000, 'financing_type' => 'habitacao'];

        $this->actingAs($this->consultant)->withSession(['proposal' => [
            'steps' => $steps,
            'current_route' => 'proposal.funding-cc-upload',
            'previous_route' => 'proposal.funding-details',
        ]]);
    }

    /** The token the CC upload page renders for holder $index. */
    private function pageToken(int $index): ?string
    {
        $titulars = $this->get(route('proposal.funding-cc-upload'))->assertOk()
            ->viewData('page')['props']['titulars'];
        foreach ($titulars as $titular) {
            if ($titular['index'] === $index) {
                return $titular['token'] ?? null;
            }
        }

        return null;
    }

    private function postUpload(int $index, string $side, ?string $token, string $who = 'rita')
    {
        return $this->post(route('proposal.upload-cc'), array_filter([
            'file' => UploadedFile::fake()->image("cc_{$who}_{$side}.jpg"),
            'titular_type' => 'account_holder',
            'titular_index' => $index,
            'document_type' => 'cc',
            'side' => $side,
            'titular_token' => $token,
        ], fn ($v) => $v !== null));
    }

    /** Front and back through the real endpoint, as the page sends them. */
    private function upload(int $index = 0, string $who = 'rita'): void
    {
        $token = $this->pageToken($index);
        $this->assertNotNull($token, "the page shows no holder {$index}");
        foreach (['front', 'back'] as $side) {
            $this->postUpload($index, $side, $token, $who)->assertOk()->assertJson(['success' => true]);
        }
    }

    /** The first-holder form, saved again with $data (the user went back and changed it). */
    private function editFirstHolder(array $data, bool $addNext = false): void
    {
        $this->get(route('proposal.first-holder'))->assertOk();
        $this->post(route('proposal.first-holder-post'), $data + ['add_next_holder' => $addNext])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function tempFiles(): array
    {
        return Storage::disk('local')->allFiles('temp/identity-documents');
    }

    public function test_replacing_the_holder_after_the_upload_discards_her_cc_with_a_warning_and_submit_refuses(): void
    {
        $this->startWizard();
        $this->upload();
        $this->assertCount(2, $this->tempFiles());

        $this->editFirstHolder($this->sofia());

        $this->get(route('proposal.funding-cc-upload'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('existingDocuments', [])
                ->where('discardedIdentityDocuments', ['Rita Titular']));
        $this->assertSame([], $this->tempFiles(), 'Rita\'s temp copies were left on disk');

        $this->post(route('proposal.funding-emit-post'))
            ->assertStatus(422)
            ->assertExactJson(['error' => 'Documentos de identificação em falta']);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertSame(0, Document::query()->count());
    }

    public function test_submit_straight_after_the_swap_refuses_and_names_whose_file_went(): void
    {
        $this->startWizard();
        $this->upload();
        $this->editFirstHolder($this->sofia());

        $this->post(route('proposal.funding-emit-post'))
            ->assertStatus(422)
            ->assertExactJson(['error' => CCDocumentController::discardedIdentityDocumentsMessage(['Rita Titular'])]);
        $this->assertSame(0, DB::table('proposals')->count());
        $this->assertSame(0, Document::query()->count());
    }

    public function test_the_new_holders_own_upload_is_filed_on_her(): void
    {
        $this->startWizard();
        $this->upload();
        $this->editFirstHolder($this->sofia());
        $this->upload(0, 'sofia');

        $this->post(route('proposal.funding-emit-post'))->assertRedirect()->assertSessionHasNoErrors();

        $holder = AccountHolder::query()->firstOrFail();
        $this->assertSame('Sofia Outra', $holder->name);
        $names = Document::query()->pluck('name')->all();
        $this->assertCount(2, $names);
        foreach ($names as $name) {
            $this->assertStringContainsString('sofia', (string) $name);
        }
    }

    public function test_correcting_the_same_holder_keeps_her_cc(): void
    {
        $this->startWizard();
        $this->upload();

        // Phone fixed, name re-typed with other case and spacing: same person.
        $this->editFirstHolder($this->holder('  rita   TITULAR ', 'Rita@Example.invalid', '1980-01-01', '939999999'));

        $this->get(route('proposal.funding-cc-upload'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('existingDocuments', 2)
                ->where('discardedIdentityDocuments', []));

        $this->post(route('proposal.funding-emit-post'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, Document::query()->count());
    }

    public function test_removing_the_second_holder_drops_his_cc(): void
    {
        $this->startWizard(secondHolder: true);
        $this->upload(0);
        $this->upload(1, 'bruno');

        $this->editFirstHolder($this->rita(), addNext: false);

        $this->get(route('proposal.funding-cc-upload'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('existingDocuments', 2)
                ->where('discardedIdentityDocuments', ['Bruno Segundo']));
        $this->assertCount(2, $this->tempFiles());
    }

    public function test_an_upload_from_a_page_that_showed_the_previous_holder_is_refused(): void
    {
        $this->startWizard();
        $ritaToken = $this->pageToken(0);
        $this->editFirstHolder($this->sofia()); // another tab

        $this->postUpload(0, 'front', $ritaToken)->assertStatus(409);
        $this->postUpload(0, 'front', null)->assertStatus(409);

        $this->assertSame([], session('proposal.cc_documents') ?? []);
        $this->assertSame([], $this->tempFiles());
    }
}
