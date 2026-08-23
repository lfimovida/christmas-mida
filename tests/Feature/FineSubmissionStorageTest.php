<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Two things at once, because they are the same file:
 *
 * 1. "Analisar FINE" does not only analyse — it also registers the PDF as a
 *    submitted FINE (BankFine), so the GC no longer has to upload the same
 *    document twice for it to appear under "FINEs submetidas".
 *
 * 2. LF-100074: that file lives on the PRIVATE disk. It used to land on the
 *    public one, where storage:link exposed it at /storage/fines/{proposal}/…
 *    to anyone at all — a FINE names the client and states their loan amount,
 *    spread and instalment. Reads now go through an authorization check:
 *    process.fines.view for internal users, the tokenized
 *    public.bank-choice.fine for the client.
 */
class FineSubmissionStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        return $user;
    }

    private function makeCreditProposal(User $creator, ?User $gc = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    private function stubExtractionSuccess(): void
    {
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted'    => ['bankName' => 'Banco Teste'],
                'confidence'   => ['bankName' => 0.9],
                'mapped'       => ['name' => 'Banco Teste'],
                'raw_response' => '{}',
            ]);
        });
    }

    /** Someone who may analyse a FINE on any process (canEditProposal 'simulation_map'). */
    private function analyst(): User
    {
        return $this->makeUser('CreditManager');
    }

    // ---- analyzeFine ALSO submits the FINE (FINEs submetidas) ------------

    public function test_analyze_fine_registers_bank_fine_on_private_disk_with_bank_linkage(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $response = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'            => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'scenario_index'  => 0,
                'bank_name'       => 'Banco Teste',
                'bank_contact_id' => $bank->id,
            ]
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('bank_fine.bank_contact_id', $bank->id);

        // A BankFine now exists — this is what feeds "FINEs submetidas" (bankFines).
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame($bank->id, $fine->bank_contact_id);
        $this->assertSame('Banco Teste', $fine->bank_name);
        $this->assertStringStartsWith('fines/' . $proposal->id, $fine->path);

        // LF-100074: stored ONCE, and on the private disk only.
        Storage::disk('private')->assertExists($fine->path);
        Storage::disk('public')->assertMissing($fine->path);

        // The returned URL is the authenticated stream, never a /storage path.
        $response->assertJsonPath(
            'bank_fine.url',
            route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id])
        );
        $this->assertStringNotContainsString('/storage/', $response->json('bank_fine.url'));

        // The FineExtraction points at the SAME stored file (no second copy).
        $this->assertDatabaseHas('fine_extractions', [
            'proposal_id' => $proposal->id,
            'stored_path' => $fine->path,
            'status'      => 'completed',
        ]);
    }

    public function test_analyze_fine_free_text_bank_registers_fine_without_contact(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // No bank_contact_id (free-text column) — the FINE keeps the typed name.
        $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'      => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'bank_name' => 'Banco Livre',
            ]
        )->assertStatus(200);

        $this->assertDatabaseHas('bank_fines', [
            'proposal_id'     => $proposal->id,
            'bank_contact_id' => null,
            'bank_name'       => 'Banco Livre',
        ]);
    }

    public function test_analyze_fine_keeps_bank_fine_even_when_extraction_fails(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');

        // Extraction hard-fails AFTER the file is stored + submitted.
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andThrow(new \RuntimeException('boom'));
        });

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $response = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        );

        // Extraction error surfaced separately (422) — but the FINE is still saved.
        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('private')->assertExists($fine->path);
        $this->assertDatabaseHas('fine_extractions', [
            'proposal_id' => $proposal->id,
            'status'      => 'failed',
        ]);
    }

    // ---- LF-100074: private storage + authenticated streaming -------------

    public function test_upload_fine_stores_on_the_private_disk_only(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertRedirect();

        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('private')->assertExists($fine->path);
        Storage::disk('public')->assertMissing($fine->path);
    }

    /**
     * The pre-fix leak: /storage/fines/... served the PDF to anyone. With the
     * file off the public disk there is nothing behind that path any more.
     */
    public function test_old_public_storage_url_no_longer_serves_a_fine(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );

        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        // Nothing is published under the web-served public root...
        Storage::disk('public')->assertMissing($fine->path);
        // ...and the app itself refuses the request when nobody is logged in.
        $this->get('/storage/' . $fine->path)->assertNotFound();
    }

    public function test_internal_stream_route_serves_the_pdf_to_an_authorized_user(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        $response = $this->actingAs($this->makeUser('CEO'))->get(
            route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id])
        );

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
    }

    public function test_internal_stream_route_requires_authentication(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // Built directly, NOT through an authenticated upload: actingAs would
        // stay in effect for the rest of the test and the guest case would
        // silently never be exercised.
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => 'fines/' . $proposal->id . '/fine.pdf',
            'original_name' => 'fine.pdf',
            'size'          => 1024,
        ]);
        Storage::disk('private')->put($fine->path, '%PDF-1.4 fake');

        $this->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]))
            ->assertRedirect(route('login'));
    }

    public function test_gc_can_stream_a_fine_of_her_own_process_but_not_another_teams(): void
    {
        Storage::fake('private');

        $hers = $this->makeCreditProposal($this->makeUser('Consultant'), $gc = $this->makeUser('CreditTeamManager'));
        $theirs = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $uploader = $this->makeUser('CreditManager');
        foreach ([$hers, $theirs] as $proposal) {
            $this->actingAs($uploader)->post(
                route('process.fines.upload', $proposal->id),
                ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
            );
        }

        $mine = BankFine::where('proposal_id', $hers->id)->firstOrFail();
        $other = BankFine::where('proposal_id', $theirs->id)->firstOrFail();

        $this->actingAs($gc)
            ->get(route('process.fines.view', ['id' => $hers->id, 'fineId' => $mine->id]))
            ->assertStatus(200);

        $this->actingAs($gc)
            ->get(route('process.fines.view', ['id' => $theirs->id, 'fineId' => $other->id]))
            ->assertStatus(403);
    }

    public function test_a_fine_cannot_be_streamed_through_another_proposal(): void
    {
        Storage::fake('private');

        $a = $this->makeCreditProposal($this->makeUser('Consultant'));
        $b = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $a->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $a->id)->firstOrFail();

        // The fine belongs to $a — asking for it under $b must not work.
        $this->actingAs($this->makeUser('CEO'))
            ->get(route('process.fines.view', ['id' => $b->id, 'fineId' => $fine->id]))
            ->assertNotFound();
    }

    public function test_consultant_cannot_stream_a_fine(): void
    {
        Storage::fake('private');

        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        // Even on their own process: FINEs are the bank managers' section.
        $this->actingAs($consultant)
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]))
            ->assertStatus(403);
    }

    public function test_delete_fine_removes_the_private_file(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $manager = $this->makeUser('CreditManager');

        $this->actingAs($manager)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('private')->assertExists($fine->path);

        $this->actingAs($manager)
            ->delete(route('process.fines.delete', ['fineId' => $fine->id]))
            ->assertRedirect();

        Storage::disk('private')->assertMissing($fine->path);
        $this->assertDatabaseMissing('bank_fines', ['id' => $fine->id]);
    }

    /**
     * The client-facing page keeps working: the bank-choice token is the
     * authorization, and the PDF is streamed out of the private disk.
     */
    public function test_public_bank_choice_streams_the_fine_from_the_private_disk(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $proposal->forceFill(['bank_choice_token' => 'tok-' . uniqid()])->save();

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        $response = $this->get(route('public.bank-choice.fine', [
            'token'  => $proposal->bank_choice_token,
            'fineId' => $fine->id,
        ]));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');

        // A wrong token gets nothing.
        $this->get(route('public.bank-choice.fine', ['token' => 'nope', 'fineId' => $fine->id]))
            ->assertNotFound();
    }

    // ---- fines:move-to-private (the backfill for FINEs already uploaded) --

    public function test_move_command_relocates_existing_public_fines(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // A FINE as it existed before the fix: row + file on the public disk.
        $legacy = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Antigo',
            'path'          => 'fines/' . $proposal->id . '/legacy.pdf',
            'original_name' => 'legacy.pdf',
            'size'          => 1024,
        ]);
        Storage::disk('public')->put($legacy->path, '%PDF-1.4 legacy');

        $this->artisan('fines:move-to-private')->assertExitCode(0);

        Storage::disk('private')->assertExists($legacy->path);
        Storage::disk('public')->assertMissing($legacy->path);
        // The emptied public directory goes too, so the old URL has nothing behind it.
        $this->assertFalse(Storage::disk('public')->exists('fines'));
        // The path is disk-relative, so the row needs no repointing.
        $this->assertSame('fines/' . $proposal->id . '/legacy.pdf', $legacy->fresh()->path);

        // And the moved file is now readable through the authenticated route.
        $this->actingAs($this->makeUser('CEO'))
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $legacy->id]))
            ->assertStatus(200);
    }

    public function test_move_command_is_idempotent_and_clears_stale_public_copies(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => 'fines/' . $proposal->id . '/both.pdf',
            'original_name' => 'both.pdf',
            'size'          => 1024,
        ]);
        // Already migrated, but a copy was left behind on the public disk.
        Storage::disk('private')->put($fine->path, '%PDF-1.4 private');
        Storage::disk('public')->put($fine->path, '%PDF-1.4 stale');

        $this->artisan('fines:move-to-private')->assertExitCode(0);
        $this->artisan('fines:move-to-private')->assertExitCode(0);

        Storage::disk('public')->assertMissing($fine->path);
        $this->assertSame('%PDF-1.4 private', Storage::disk('private')->get($fine->path));
    }

    /**
     * The deploy trap no Storage::fake() test can see.
     *
     * docker/entrypoint.sh runs 
                                                                                
                           APPLICATION IN PRODUCTION.                           
                                                                                

   WARN  Command cancelled.   as ROOT while apache
     * serves as www-data, and the private disk is visibility=private (0600). If
     * the ownership fix-up runs BEFORE the artisan block, every FINE this
     * migration moves ends up root-owned and unreadable by the application:
     * each one 404s after the deploy while the migration reports success, and
     * every new upload 500s. The failure is silent end to end, so pin the
     * ordering in the script itself.
     */
    public function test_the_entrypoint_fixes_ownership_after_running_artisan(): void
    {
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

        $migrate = strrpos($entrypoint, 'php artisan migrate --force');
        $chown = strrpos($entrypoint, 'chown -R www-data:www-data storage bootstrap/cache');

        $this->assertNotFalse($migrate, 'entrypoint no longer runs migrations');
        $this->assertNotFalse($chown, 'entrypoint no longer fixes storage ownership');
        $this->assertGreaterThan(
            $migrate,
            $chown,
            'storage ownership must be re-applied AFTER artisan runs as root, '
                . 'or the FINEs moved by fines:move-to-private are unreadable by www-data'
        );
    }

    /** The moved FINE has to come back through the disk, and be locked down. */
    public function test_moved_fine_is_readable_back_and_locked_down_on_the_real_disk(): void
    {
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $relative = 'fines/' . $proposal->id . '/real-' . uniqid() . '.pdf';

        Storage::disk('public')->put($relative, '%PDF-1.4 real');
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => $relative,
            'original_name' => 'real.pdf',
            'size'          => 13,
        ]);

        try {
            $this->artisan('fines:move-to-private')->assertExitCode(0);

            $this->assertFalse(Storage::disk('public')->exists($relative));
            $this->assertTrue(Storage::disk(ProcessManagementController::FINE_DISK)->exists($relative));
            $this->assertSame(
                '%PDF-1.4 real',
                Storage::disk(ProcessManagementController::FINE_DISK)->get($relative)
            );
            $this->assertSame('0600', substr(sprintf(
                '%o',
                fileperms(Storage::disk(ProcessManagementController::FINE_DISK)->path($relative))
            ), -4));
        } finally {
            Storage::disk(ProcessManagementController::FINE_DISK)->delete($relative);
            Storage::disk('public')->delete($relative);
        }
    }
}
