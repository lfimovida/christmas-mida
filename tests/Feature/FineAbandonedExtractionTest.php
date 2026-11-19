<?php

namespace Tests\Feature;

use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FineExtraction;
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
 * LF-100130 — a análise grava o PDF antes da confirmação; «Cancelar» e a
 * limpeza diária não podem deixar ficheiro nem caminho pendurados.
 */
class FineAbandonedExtractionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->mock(FineExtractionService::class, fn ($m) => $m->shouldReceive('extractFromPdf')->andReturn([
            'extracted' => ['bankName' => 'Banco Teste'], 'confidence' => [], 'mapped' => ['name' => 'x'], 'raw_response' => '{}',
        ]));
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    private function proposal(?User $gc = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $this->user('Consultant')->id, 'credit_manager_id' => $gc?->id,
            'stage' => 'Novo', 'priority' => 'media',
        ]);
    }

    private function analyse(User $by, Proposal $p): FineExtraction
    {
        $id = $this->actingAs($by)->post(route('process.analyze-fine', $p->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
            'bank_name' => 'Banco Teste',
        ], ['Accept' => 'application/json'])->json('extraction_id');

        return FineExtraction::findOrFail($id);
    }

    private function submitted(Proposal $p, FineExtraction $e, User $by): void
    {
        BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'Banco Teste', 'path' => $e->stored_path, 'original_name' => 'fine.pdf', 'size' => 1, 'uploaded_by' => $by->id]);
    }

    private function cancel(User $by, Proposal $p, FineExtraction $e)
    {
        return $this->actingAs($by)->postJson(route('process.fines.cancel-analysed', [$p->id, $e->id]));
    }

    private function age(FineExtraction $e, int $hours): void
    {
        FineExtraction::whereKey($e->id)->update(['created_at' => now()->subHours($hours)]);
    }

    /** O estado de partida do cartão: sem cancelar, ficheiro e linha ficam. */
    public function test_analyse_leaves_row_and_file_until_cancelled(): void
    {
        $e = $this->analyse($this->user('CreditManager'), $this->proposal());

        $this->assertNotNull($e->stored_path);
        Storage::disk('private')->assertExists($e->stored_path);
    }

    public function test_cancel_deletes_file_and_marks_row_cancelled_and_is_idempotent(): void
    {
        $p = $this->proposal();
        $by = $this->user('CreditManager');
        $e = $this->analyse($by, $p);
        $path = $e->stored_path;

        $this->cancel($by, $p, $e)->assertOk()->assertJson(['success' => true]);

        Storage::disk('private')->assertMissing($path);
        $e->refresh();
        $this->assertSame('cancelled', $e->status);
        $this->assertNull($e->stored_path);
        $this->assertNull($e->extracted);
        $this->assertNull($e->mapped);

        $this->cancel($by, $p, $e)->assertOk()->assertJson(['success' => true]);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_cancel_refused_for_a_gc_outside_the_process_and_for_a_consultant(): void
    {
        $owner = $this->user('CreditTeamManager');
        $p = $this->proposal($owner);
        $e = $this->analyse($owner, $p);

        $this->cancel($this->user('CreditTeamManager'), $p, $e)->assertForbidden();
        $this->cancel($this->user('Consultant'), $p, $e)->assertForbidden();

        $e->refresh();
        $this->assertSame('completed', $e->status);
        Storage::disk('private')->assertExists($e->stored_path);
    }

    public function test_cancel_of_another_process_extraction_is_404(): void
    {
        $by = $this->user('CreditManager');
        $e = $this->analyse($by, $this->proposal());

        $this->cancel($by, $this->proposal(), $e)->assertNotFound();
        Storage::disk('private')->assertExists($e->refresh()->stored_path);
    }

    public function test_cancel_never_touches_a_file_already_submitted_as_a_bank_fine(): void
    {
        $p = $this->proposal();
        $by = $this->user('CreditManager');
        $e = $this->analyse($by, $p);
        $this->submitted($p, $e, $by);

        $this->cancel($by, $p, $e)->assertStatus(409);

        Storage::disk('private')->assertExists($e->stored_path);
        $this->assertSame('completed', $e->refresh()->status);
    }

    public function test_cleanup_removes_old_orphan_keeps_recent_and_applied(): void
    {
        $p = $this->proposal();
        $by = $this->user('CreditManager');

        $old = $this->analyse($by, $p);
        $recent = $this->analyse($by, $p);
        $applied = $this->analyse($by, $p);
        $this->submitted($p, $applied, $by);
        $this->age($old, 25);
        $this->age($applied, 48);
        $this->age($recent, 2);
        $oldPath = $old->stored_path;

        // The applied row never enters the query (NOT EXISTS on bank_fines),
        // so the in-loop isApplied() race guard counts nothing.
        $this->artisan('fines:purge-abandoned')
            ->expectsOutputToContain('kept (applied): 0; failed: 0')
            ->assertSuccessful();

        Storage::disk('private')->assertMissing($oldPath);
        $this->assertSame('abandoned', $old->refresh()->status);
        $this->assertNull($old->stored_path);
        Storage::disk('private')->assertExists($recent->refresh()->stored_path);
        $this->assertSame('completed', $recent->status);
        Storage::disk('private')->assertExists($applied->refresh()->stored_path);
        $this->assertSame('completed', $applied->status);
    }

    public function test_cleanup_dry_run_changes_nothing_and_is_scheduled_daily(): void
    {
        $old = $this->analyse($this->user('CreditManager'), $this->proposal());
        $this->age($old, 30);

        $this->artisan('fines:purge-abandoned --dry-run')->assertSuccessful();
        Storage::disk('private')->assertExists($old->refresh()->stored_path);

        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($ev) => str_contains($ev->command, 'fines:purge-abandoned'));
        $this->assertCount(1, $events);
        $this->assertSame('50 6 * * *', $events->first()->expression);
    }

    /** LF-100130: uma análise a decorrer não se cancela (a corrida reescreveria a linha sem caminho). */
    public function test_cancel_while_extraction_is_processing_is_409_and_keeps_file(): void
    {
        $p = $this->proposal();
        $by = $this->user('CreditManager');
        $e = $this->analyse($by, $p);
        FineExtraction::whereKey($e->id)->update(['status' => 'processing']);

        $this->cancel($by, $p, $e)->assertStatus(409);

        Storage::disk('private')->assertExists($e->stored_path);
        $this->assertSame('processing', $e->refresh()->status);
    }

    public function test_dry_run_lists_each_candidate_and_skips_applied_rows(): void
    {
        $p = $this->proposal();
        $by = $this->user('CreditManager');
        $old = $this->analyse($by, $p);
        $applied = $this->analyse($by, $p);
        $this->submitted($p, $applied, $by);
        $this->age($old, 30);
        $this->age($applied, 30);

        $this->artisan('fines:purge-abandoned --dry-run')
            ->expectsOutputToContain('#'.$old->id.' proposal '.$p->id)
            ->doesntExpectOutputToContain('#'.$applied->id.' proposal')
            ->expectsOutputToContain('would purge: 1')
            ->assertSuccessful();
        Storage::disk('private')->assertExists($old->refresh()->stored_path);
    }

    public function test_discard_unapplied_reports_a_failed_delete_and_keeps_the_path(): void
    {
        $e = $this->analyse($this->user('CreditManager'), $this->proposal());
        $path = $e->stored_path;

        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('exists')->with($path)->andReturn(true);
        $disk->shouldReceive('delete')->with($path)->andReturn(false);
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->assertFalse($e->discardUnapplied(FineExtraction::STATUS_CANCELLED));
        $this->assertSame($path, $e->refresh()->stored_path);
        $this->assertSame('completed', $e->status);
    }

    public function test_mida_fine_summary_hides_cancelled_and_abandoned_rows(): void
    {
        $p = $this->proposal();
        $ceo = $this->user('CEO');
        $by = $this->user('CreditManager');
        $keep = $this->analyse($by, $p);
        foreach ([FineExtraction::STATUS_CANCELLED, FineExtraction::STATUS_ABANDONED] as $st) {
            $x = $this->analyse($by, $p);
            $x->discardUnapplied($st);
        }

        $out = app(\App\Services\Mida\MidaToolRegistry::class)
            ->execute('get_fine_summary', ['process_id' => $p->id], $ceo);
        $data = json_decode($out['content'], true);

        $this->assertSame([$keep->id], array_column($data['extractions'] ?? [], 'id'), $out['content']);
    }

    /** Um PDF cancelado também sai no expurgo RGPD (pasta fines/{processo}). */
    public function test_rgpd_purge_removes_a_pending_analysis_file(): void
    {
        $p = $this->proposal();
        $e = $this->analyse($this->user('CreditManager'), $p);

        \App\Http\Controllers\ProcessManagementController::purgeFines($p);

        Storage::disk('private')->assertMissing($e->stored_path);
    }

    // -- LF-100861: rules no test pinned (audit round 2, mutants on main a824dfb6b) --

    /** Mutant F9 (`raw_response` kept): the daily purge leaves none of the AI's reading of the client's FINE on the row. */
    public function test_lf100861_the_purge_leaves_no_ai_output_on_the_row(): void
    {
        $e = $this->analyse($this->user('CreditManager'), $this->proposal());
        FineExtraction::whereKey($e->id)->update(['raw_response' => '{"titular":"Ana Cliente","nif":"245678913"}', 'error_message' => 'aviso']);
        $this->age($e, 25);

        $this->artisan('fines:purge-abandoned')->assertSuccessful();

        $row = \Illuminate\Support\Facades\DB::table('fine_extractions')->where('id', $e->id)->first();
        $this->assertSame('abandoned', $row->status);
        foreach (['stored_path', 'extracted', 'confidence', 'mapped', 'scenarios', 'raw_response', 'error_message'] as $column) {
            $this->assertNull($row->{$column}, "{$column} survived the purge");
        }
    }

    /** Mutant F4 (always SUCCESS): a file the disk refuses to delete fails the run, so the scheduler log shows it; the row keeps its path for the next run. */
    public function test_lf100861_a_file_the_disk_refuses_to_delete_fails_the_purge(): void
    {
        $e = $this->analyse($this->user('CreditManager'), $this->proposal());
        $this->age($e, 25);
        $path = $e->stored_path;

        $disk = \Mockery::mock(Storage::disk('private'));
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);

        $this->artisan('fines:purge-abandoned')->assertFailed();
        $this->assertSame($path, $e->refresh()->stored_path);
    }
}
