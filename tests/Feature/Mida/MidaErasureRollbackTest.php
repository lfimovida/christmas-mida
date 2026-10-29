<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\ProcessErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaErasureRollbackTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private function scenario(): array
    {
        $this->setUpProcessEmail();
        $user = $this->staff('CEO', 'erasure@synthetic.test');
        [$a] = $this->creditProcess($user, 'LF-ERASURE-A', 'Synthetic Alpha');
        [$b] = $this->creditProcess($user, 'LF-ERASURE-B', 'Synthetic Beta');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Consulta de processos']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $snapshot = $store->snapshot([$a->id, $b->id], $user);
        $store->write($message, [['proposal_id' => $a->id, 'content' => 'PRIVATE_A'], ['proposal_id' => $b->id, 'content' => 'PRIVATE_B'], ['content' => 'GENERAL']], $user, $snapshot);

        return [$user, $a, $b, $chat, $message, $store, $snapshot];
    }

    public static function engines(): array
    {
        return [['InnoDB'], ['MyISAM']];
    }

    #[DataProvider('engines')]
    public function test_rollback_preserves_bytes_and_rejects_pre_delete_tokens(string $engine): void
    {
        DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL, position INT UNSIGNED NOT NULL, proposal_id BIGINT UNSIGNED NULL, content LONGTEXT NULL, state VARCHAR(16) NOT NULL DEFAULT "active", lifecycle_version BIGINT UNSIGNED NULL, email_dependencies LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE KEY (message_id, position)) ENGINE='.$engine);
        try {
            [$user, $a, $b, $chat, $message, $store, $snapshot] = $this->scenario();
            DB::beginTransaction();
            ProcessErasureService::collectFor($a->id);
            $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
            $this->assertDatabaseHas('mida_message_fragments', ['proposal_id' => $a->id, 'content' => 'PRIVATE_A', 'state' => 'active']);
            $pending = DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure');
            $this->assertStringNotContainsString('Synthetic Alpha', $pending);
            $this->assertStringNotContainsString('PRIVATE_A', $pending);
            DB::rollBack();
            $this->assertSame("PRIVATE_A\n\nPRIVATE_B\n\nGENERAL", $message->fresh()->content);
            $this->assertSame('Consulta de processos', $chat->fresh()->title);
            $this->assertFalse($store->current($a->id, $snapshot[$a->id], $user));
            $new = $store->snapshot([$a->id], $user);
            $this->assertGreaterThan($snapshot[$a->id], $new[$a->id]);
            $this->assertTrue($store->current($a->id, $new[$a->id], $user));
        } finally {
            DB::statement('DROP TEMPORARY TABLE mida_message_fragments');
        }
    }

    public function test_commit_purges_source_fragments_and_is_idempotent(): void
    {
        [$user, $a, $b, $chat, $message, $store] = $this->scenario();
        $collected = DB::transaction(function () use ($a): array {
            $collected = ProcessErasureService::collectFor($a->id);
            $a->delete();
            ProcessErasureService::deleteRowsFor($collected);

            return $collected;
        });
        $store->finishErasure($a->id, $collected['mida']['token']);
        $store->finishErasure($a->id, $collected['mida']['token']);
        $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A']);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
        $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('revoked'));
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
    }

    public function test_pending_plan_is_preserved_and_stale_rollback_cannot_undo_a_newer_withdrawal(): void
    {
        [$user, $a, $b, $chat, $message, $store] = $this->scenario();
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();
        DB::beginTransaction();
        $collected = ProcessErasureService::collectFor($a->id);
        $pending = $store->lifecycleConnection()->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure');
        $failure = null;
        try {
            $store->purge($a->id);
        } catch (\RuntimeException $exception) {
            $failure = $exception;
        }
        $this->assertNotNull($failure);
        $this->assertSame('Mida lifecycle operation pending.', $failure->getMessage());
        $this->assertSame($pending, $store->lifecycleConnection()->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
        DB::rollBack();
        $consent = \App\Models\ProposalRgpdConsent::where('proposal_id', $a->id)->firstOrFail();
        $this->assertSame(\App\Services\RgpdConsentWithdrawalService::RESULT_OK,
            \App\Services\RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, \Illuminate\Http\Request::create('/synthetic')));
        // An obsolete callback cannot undo the later, recorded withdrawal.
        $store->rollbackErasure($a->id, $collected['mida']['token']);
        $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('revoked'));
        $this->assertSame([], $store->snapshot([$a->id], $user));
        $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
    }

    public function test_reconciliation_after_lost_connection_preserves_unchanged_source(): void
    {
        [$user, $a, $b, $chat, $message, $store, $snapshot] = $this->scenario();
        $store->beginErasure($a, null, false);
        DB::disconnect('mida_lifecycle_gate');
        app(MidaFragmentStore::class)->reconcileErasure($a->id);
        $this->assertSame("PRIVATE_A\n\nPRIVATE_B\n\nGENERAL", $message->fresh()->content);
        $this->assertFalse($store->current($a->id, $snapshot[$a->id], $user));
    }

    public function test_independent_connection_cannot_acquire_an_active_erasure_lease(): void
    {
        [$user, $a, $b, $chat, $message, $store] = $this->scenario();
        $token = $store->beginErasure($a, null, false);
        config(['database.connections.mida_erasure_probe' => config('database.connections.mysql')]);
        $probe = DB::connection('mida_erasure_probe');
        $name = 'mida-erasure:'.substr(hash('sha256', $probe->getDatabaseName()), 0, 16).':'.$a->id;
        try {
            $this->assertNotSame(DB::connection('mida_lifecycle_gate')->selectOne('SELECT CONNECTION_ID() AS id')->id, $probe->selectOne('SELECT CONNECTION_ID() AS id')->id);
            $this->assertSame(0, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
            $store->rollbackErasure($a->id, $token);
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$name]);
            DB::purge('mida_erasure_probe');
        }
    }

    public function test_myisam_partial_source_change_cannot_restore_old_private_bytes(): void
    {
        DB::statement('CREATE TEMPORARY TABLE account_holders (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, funding_proposal_id BIGINT UNSIGNED, name VARCHAR(255), email VARCHAR(255), phone_number VARCHAR(255), nif VARCHAR(255), first_holder BOOLEAN, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        try {
            [$user, $a, $b, $chat, $message, $store, $snapshot] = $this->scenario();
            DB::beginTransaction();
            ProcessErasureService::collectFor($a->id);
            DB::table('account_holders')->whereIn('funding_proposal_id', DB::table('funding_proposals')->where('proposal_id', $a->id)->select('id'))->delete();
            DB::rollBack();
            $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A']);
            $this->assertFalse($store->current($a->id, $snapshot[$a->id], $user));
            $this->assertNotEmpty($store->snapshot([$a->id], $user));
        } finally {
            DB::statement('DROP TEMPORARY TABLE account_holders');
        }
    }

    public function test_cleanup_failure_retains_discovery_for_safe_retry(): void
    {
        [$user, $a, $b, $chat, $message, $store] = $this->scenario();
        $token = $store->beginErasure($a, null, false);
        $a->delete();
        // A broken temporary partition simulates a partial MyISAM cleanup failure.
        DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT, proposal_id BIGINT, content LONGTEXT, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        try {
            $store->finishErasure($a->id, $token);
            $this->fail('Expected cleanup failure.');
        } catch (\RuntimeException $exception) {
            $this->assertNotNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
            $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('revoked'));
        } finally {
            DB::statement('DROP TEMPORARY TABLE mida_message_fragments');
        }
        $store->reconcileErasure($a->id);
        $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A']);
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
    }
}
