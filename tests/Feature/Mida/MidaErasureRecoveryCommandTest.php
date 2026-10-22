<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaErasureRecoveryCommandTest extends TestCase
{
    // Recovery deliberately refuses caller transactions: crash scenarios need
    // committed fixtures and a genuinely separate lifecycle/lease connection.
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    public static function tearDownAfterClass(): void
    {
        // Truncation removes migration-seeded settings needed by later classes.
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                DB::disconnect('mida_lifecycle_gate');
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function scenario(): array
    {
        $this->setUpProcessEmail();
        config(['process_email.ai_summaries' => false, 'services.mida.enabled' => false]);
        $user = $this->staff('CEO', 'recovery@synthetic.test');
        [$proposal, $holder] = $this->creditProcess($user, 'LF-RECOVERY', 'Synthetic Recovery');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Synthetic recovery']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $snapshot = $store->snapshot([$proposal->id], $user);
        $store->write($message, [['proposal_id' => $proposal->id, 'content' => 'SYNTHETIC_PRIVATE'], ['content' => 'GENERAL']], $user, $snapshot);
        $store->beginErasure($proposal, null, false);

        return [$proposal, $holder, $message, $store];
    }

    private function pending(int $id): mixed
    {
        return DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $id)->value('pending_erasure');
    }

    public function test_lost_connection_recovers_unchanged_source_and_repeats_without_reconstructing_bytes(): void
    {
        [$proposal, , $message] = $this->scenario();
        // Simulate a fragment already lost before interruption. Reconciliation
        // may clear the fence, but it cannot reconstruct deleted bytes.
        DB::table('mida_message_fragments')->where('proposal_id', $proposal->id)->delete();
        DB::disconnect('mida_lifecycle_gate');
        $this->artisan('mida:reconcile-erasures')->expectsOutput('Pending: 1; recovered: 1; retry: 0.')->assertSuccessful();
        $this->assertNull($this->pending($proposal->id));
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SYNTHETIC_PRIVATE']);
        $this->assertSame('GENERAL', $message->fresh()->content);
        $this->assertDatabaseHas('proposals', ['id' => $proposal->id]);
        $this->artisan('mida:reconcile-erasures')->expectsOutput('Pending: 0; recovered: 0; retry: 0.')->assertSuccessful();
    }

    public function test_unchanged_source_keeps_existing_fragment_bytes(): void
    {
        [$proposal, , $message] = $this->scenario();
        DB::disconnect('mida_lifecycle_gate');
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertSame("SYNTHETIC_PRIVATE\n\nGENERAL", $message->fresh()->content);
        $this->assertNull($this->pending($proposal->id));
    }

    public function test_missing_proposal_finishes_existing_plan_without_deleting_other_source_records(): void
    {
        [$proposal, , $message] = $this->scenario();
        [$other, $otherHolder] = $this->creditProcess(\App\Models\User::findOrFail($proposal->creator_id), 'LF-RECOVERY-OTHER', 'Synthetic Other');
        $proposal->delete();
        DB::disconnect('mida_lifecycle_gate');
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertNull($this->pending($proposal->id));
        $this->assertSame('GENERAL', $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SYNTHETIC_PRIVATE']);
        $this->assertDatabaseHas('proposals', ['id' => $other->id]);
        $this->assertDatabaseHas('account_holders', ['id' => $otherHolder->id]);
    }

    public function test_partial_source_change_purges_old_fragments_without_restoring_source(): void
    {
        [$proposal, $holder, $message] = $this->scenario();
        $holder->delete();
        DB::disconnect('mida_lifecycle_gate');
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertNull($this->pending($proposal->id));
        $this->assertSame('GENERAL', $message->fresh()->content);
        $this->assertDatabaseMissing('account_holders', ['id' => $holder->id]);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SYNTHETIC_PRIVATE']);
    }

    public function test_active_peer_lease_keeps_pending_plan_for_retry(): void
    {
        [$proposal, , , $store] = $this->scenario();
        DB::disconnect('mida_lifecycle_gate');
        config(['database.connections.mida_recovery_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'mida_recovery_peer'])]);
        $peer = DB::connection('mida_recovery_peer');
        $lock = 'mida-erasure:'.substr(hash('sha256', $peer->getDatabaseName()), 0, 16).':'.$proposal->id;
        try {
            $this->assertSame(1, (int) $peer->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired);
            $this->artisan('mida:reconcile-erasures')->expectsOutput('Pending: 1; recovered: 0; retry: 1.')->assertFailed();
            $this->assertNotNull($this->pending($proposal->id));
        } finally {
            $peer->select('SELECT RELEASE_LOCK(?)', [$lock]);
            DB::purge('mida_recovery_peer');
        }
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertNull($this->pending($proposal->id));
    }

    public function test_dry_run_and_limit_validation_do_not_mutate_pending_plan(): void
    {
        [$proposal] = $this->scenario();
        $before = $this->pending($proposal->id);
        DB::disconnect('mida_lifecycle_gate');
        $this->artisan('mida:reconcile-erasures --dry-run --limit=1')->expectsOutput('[dry-run] Pending: 1; recovered: 0; retry: 0.')->assertSuccessful();
        $this->assertSame($before, $this->pending($proposal->id));
        $this->artisan('mida:reconcile-erasures --limit=0')->assertExitCode(2);
        $this->assertSame($before, $this->pending($proposal->id));
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
    }

    public function test_one_bad_plan_does_not_block_other_processes_or_leak_exception_content(): void
    {
        [$proposal, , , $store] = $this->scenario();
        $connection = DB::connection('mida_lifecycle_gate');
        // The malformed plan comes first, so a later valid process demonstrates
        // that one failure does not stop the rest of the bounded batch.
        $connection->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->update(['pending_erasure' => '{"token":2,"signature":"SENSITIVE_EXCEPTION_MARKER","plan":null}']);
        [$next] = $this->creditProcess(\App\Models\User::findOrFail($proposal->creator_id), 'LF-RECOVERY-NEXT', 'Synthetic Next');
        $store->beginErasure($next, null, false);
        DB::disconnect('mida_lifecycle_gate');
        $this->assertSame(1, Artisan::call('mida:reconcile-erasures'));
        $this->assertStringContainsString('Pending: 2; recovered: 1; retry: 1.', Artisan::output());
        $this->assertStringNotContainsString('SENSITIVE_EXCEPTION_MARKER', Artisan::output());
        $this->assertStringNotContainsString('SQL', Artisan::output());
        $this->assertNull($this->pending($next->id));
        $this->assertNotNull($this->pending($proposal->id));
        $connection->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->delete();
    }

    public function test_command_refuses_uncommitted_source_outcome(): void
    {
        [$proposal] = $this->scenario();
        DB::disconnect('mida_lifecycle_gate');
        DB::beginTransaction();
        try {
            $this->artisan('mida:reconcile-erasures')->assertFailed();
            $this->assertNotNull($this->pending($proposal->id));
        } finally {
            DB::rollBack();
        }
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
    }

    public function test_scheduler_keeps_recovery_active_with_feature_flags_off(): void
    {
        config(['process_email.ai_summaries' => false, 'services.mida.enabled' => false]);
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command ?? '', 'mida:reconcile-erasures'));
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
