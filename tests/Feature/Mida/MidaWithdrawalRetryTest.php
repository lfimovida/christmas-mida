<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaWithdrawalRetryTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    private bool $changedSchema = false;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', config('database.default'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertContains(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1']);
        $this->assertSame('test_lf_seguros', DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('mida_withdrawal_blocker');
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            if ($this->changedSchema) {
                RefreshDatabaseState::$migrated = false;
            }
            parent::tearDown();
        }
    }

    private function scenario(): array
    {
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        $owner = $this->staff('CEO', 'withdrawal@synthetic.test');
        [$a, , $consent] = $this->creditProcess($owner, 'LF-WITHDRAWAL-A', 'Synthetic Withdrawal Alpha');
        [$b] = $this->creditProcess($owner, 'LF-WITHDRAWAL-B', 'Synthetic Withdrawal Beta');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $message = $chat->messages()->create(['role' => 'assistant']);
        $store = app(MidaFragmentStore::class);
        $versions = $store->snapshot([$a->id, $b->id], $owner);
        $store->write($message, [
            ['proposal_id' => $a->id, 'proposal_ids' => [$a->id, $b->id], 'content' => 'PRIVATE_A_AND_B'],
            ['proposal_id' => $b->id, 'content' => 'INDEPENDENT_B'],
            ['content' => 'GENERAL'],
        ], $owner, $versions);

        return [$owner, $a, $b, $consent, $chat, $message, $store, $versions];
    }

    public static function locksAndEngines(): array
    {
        return [['process', 'InnoDB'], ['user', 'InnoDB'], ['process', 'MyISAM'], ['user', 'MyISAM']];
    }

    #[DataProvider('locksAndEngines')]
    public function test_withdrawal_accepts_while_real_other_connection_holds_mida_lock_and_new_process_retries(string $resource, string $engine): void
    {
        if ($engine === 'MyISAM') {
            $this->changedSchema = true;
            foreach (['mida_messages', 'mida_conversations', 'mida_message_fragments', 'mida_message_proposals', 'mida_memories', 'proposal_rgpd_consents'] as $table) {
                $this->assertSame(0, DB::table($table)->count());
                foreach (Schema::getForeignKeys($table) as $foreign) {
                    Schema::table($table, fn ($blueprint) => $blueprint->dropForeign($foreign['name']));
                }
                DB::statement('ALTER TABLE `'.$table.'` ENGINE=MyISAM');
            }
        }
        [$owner, $a, $b, $consent, $chat, $message, $store, $versions] = $this->scenario();
        $memory = app(MidaMemoryService::class)->remember($owner, 'working_note', 'Synthetic Withdrawal Alpha prefere manhãs.');
        $this->assertTrue($memory['ok']);
        $memoryId = $memory['memory']->id;
        $legacy = $chat->messages()->create(['role' => 'assistant', 'content' => 'LEGACY_A']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $legacy->id, 'proposal_id' => $a->id]);
        config(['database.connections.mida_withdrawal_blocker' => config('database.connections.'.config('database.default'))]);
        $blocker = DB::connection('mida_withdrawal_blocker');
        $name = 'mida-rgpd:'.substr(hash('sha256', $blocker->getDatabaseName()), 0, 16).':'.$resource.':'.($resource === 'process' ? $a->id : $owner->id);
        $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $blocker->selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertSame(1, (int) $blocker->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        try {
            $this->post(route('public.rgpd.reject', $consent->token), ['nif' => $consent->client_nif])->assertRedirect();
            $this->assertNotNull($consent->fresh()->rejected_at);
            $this->assertSame('Recusado RGPD', $a->fresh()->stage);
            $this->assertSame([$a->id], $store->withdrawnProcessIds([$a->id]));
            $pending = DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure');
            $plan = json_decode($pending, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('consent_withdrawal', $plan['kind']);
            $this->assertContains($memoryId, $plan['plan']['memory_ids']);
            $this->assertStringNotContainsString('PRIVATE_A_AND_B', $pending);
            $this->assertStringNotContainsString('Synthetic Withdrawal Alpha', $pending);
            $this->assertDatabaseHas('mida_message_fragments', ['content' => 'PRIVATE_A_AND_B']);
        } finally {
            $blocker->select('SELECT RELEASE_LOCK(?)', [$name]);
        }
        $replacement = new MidaFragmentStore;
        $this->assertFalse($replacement->current($a->id, $versions[$a->id], $owner));
        $this->assertSame("INDEPENDENT_B\n\nGENERAL", $message->fresh()->content);
        $this->assertSame('Removido', $legacy->fresh()->content);
        $this->assertSame('', app(MidaMemoryService::class)->promptBlock($owner));
        $this->app->instance(MidaFragmentStore::class, $replacement);
        $this->artisan('mida:retry-withdrawal-purges')->assertSuccessful();
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
        $this->assertDatabaseMissing('mida_memories', ['id' => $memoryId]);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A_AND_B']);
        $this->assertDatabaseHas('mida_message_fragments', ['content' => 'INDEPENDENT_B', 'state' => 'active']);
        $this->assertDatabaseHas('mida_messages', ['id' => $legacy->id, 'content' => 'Removido']);
        $version = DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('version');
        $this->artisan('mida:retry-withdrawal-purges')->assertSuccessful();
        $this->assertSame($version, DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('version'));
    }

    public function test_outer_rollback_retains_durable_plan_and_old_erasure_callback_cannot_restore_it(): void
    {
        [$owner, $a, $b, $consent, $chat, $message, $store, $versions] = $this->scenario();
        DB::beginTransaction();
        try {
            $oldToken = $store->beginErasure($a);
            $plan = RgpdConsentWithdrawalService::midaPurgePlan($a);
            $token = $store->beginWithdrawal($a->id, $plan);
            $this->assertGreaterThan($oldToken, $token);
            $this->assertTrue($store->retryWithdrawalPurge($a->id));
            $this->assertNotNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
        } finally {
            DB::rollBack();
        }
        $replacement = new MidaFragmentStore;
        $this->assertSame([], $replacement->snapshot([$a->id], $owner));
        $this->assertSame("INDEPENDENT_B\n\nGENERAL", $message->fresh()->content);
        $this->assertTrue($replacement->retryWithdrawalPurge($a->id));
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
        $store->rollbackErasure($a->id, $oldToken);
        $store->finishErasure($a->id, $oldToken);
        $this->assertFalse($replacement->current($a->id, $versions[$a->id], $owner));
    }

    public function test_changed_withdrawal_epoch_discards_materialized_batch_without_repeating_callback(): void
    {
        [$owner, $a, $b, $consent, $chat, $message, $store] = $this->scenario();
        $calls = 0;
        try {
            $store->readMessages(new \Illuminate\Database\Eloquent\Collection([$message]), function () use ($store, $a, $message, &$calls): string {
                $calls++;
                $materialized = $message->content;
                $store->beginWithdrawal($a->id, RgpdConsentWithdrawalService::midaPurgePlan($a));

                return $materialized;
            }, $owner);
            $this->fail('A batch materialized across revocation must not return private bytes.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('O contexto da Mida deixou de estar disponível.', $exception->getMessage());
        }
        $this->assertSame(1, $calls);
        $this->assertSame("INDEPENDENT_B\n\nGENERAL", $message->fresh()->content);
    }

    public function test_duplicate_publication_merges_discovery_without_losing_receipt_hashes(): void
    {
        [$owner, $a, $b, $consent, $chat, $message, $store] = $this->scenario();
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($a);
        $hash = str_repeat('a', 64);
        $plan['argument_receipts'] = [$hash];
        $first = $store->beginWithdrawal($a->id, $plan);
        $this->assertSame($first, $store->beginWithdrawal($a->id, $plan));
        $plan['lead_ids'] = [1234567];
        $this->assertGreaterThan($first, $store->beginWithdrawal($a->id, $plan));
        $this->assertContains(1234567, $store->pendingWithdrawalLeadIds());
        $this->assertContains($hash, $store->pendingWithdrawalReceiptHashes());
        $this->assertSame([], $store->snapshot([$a->id], $owner));
    }

    public function test_busy_first_page_does_not_starve_next_pending_process(): void
    {
        [$owner, $a, $b, $consent, $chat, $message, $store] = $this->scenario();
        $store->beginWithdrawal($a->id, RgpdConsentWithdrawalService::midaPurgePlan($a));
        $store->beginWithdrawal($b->id, RgpdConsentWithdrawalService::midaPurgePlan($b));
        config(['database.connections.mida_withdrawal_blocker' => config('database.connections.'.config('database.default'))]);
        $blocker = DB::connection('mida_withdrawal_blocker');
        $name = 'mida-rgpd:'.substr(hash('sha256', $blocker->getDatabaseName()), 0, 16).':process:'.$a->id;
        $this->assertSame(1, (int) $blocker->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        try {
            $this->assertSame([$a->id], $store->pendingWithdrawalIds(1));
            $this->artisan('mida:retry-withdrawal-purges', ['--limit' => 1])->assertExitCode(1);
            $this->assertSame([$b->id], (new MidaFragmentStore)->pendingWithdrawalIds(1));
            $this->artisan('mida:retry-withdrawal-purges', ['--limit' => 1])->assertSuccessful();
            $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $b->id)->value('pending_erasure'));
            $this->assertNotNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
        } finally {
            $blocker->select('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public function test_emit_message_does_not_reuse_batch_cache_after_withdrawal_inside_emitter(): void
    {
        [$owner, $a, $b, $consent, $chat, $message, $store] = $this->scenario();
        $sent = $store->emitMessage($message, $owner, function ($fresh) use ($store, $a): string {
            $store->beginWithdrawal($a->id, RgpdConsentWithdrawalService::midaPurgePlan($a));

            return $fresh->content;
        });
        $this->assertSame("INDEPENDENT_B\n\nGENERAL", $sent);
    }

    public function test_cleanup_locks_argument_only_owner_and_late_link_owner_before_mutating_any_owner(): void
    {
        $this->setUpProcessEmail();
        $earlyOwner = $this->staff('CEO', 'earlier-withdrawal@synthetic.test');
        [$owner, $a, $b, $consent, $chat, $message, $store] = $this->scenario();
        $earlyChat = MidaConversation::create(['user_id' => $earlyOwner->id, 'title' => 'Consulta de processos']);
        $argumentMessage = $earlyChat->messages()->create(['role' => 'assistant', 'content' => 'ARGUMENT_ONLY']);
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($a);
        $plan['argument_message_ids'] = [$argumentMessage->id];
        $store->beginWithdrawal($a->id, $plan);
        // This link did not exist when the withdrawal plan was captured.
        $lateMessage = $earlyChat->messages()->create(['role' => 'assistant', 'content' => 'LATE_PRIVATE_A']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $lateMessage->id, 'proposal_id' => $a->id]);
        $this->assertTrue($store->retryWithdrawalPurge($a->id));
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('pending_erasure'));
        $this->assertDatabaseHas('mida_messages', ['id' => $lateMessage->id, 'content' => 'Removido']);
        $this->assertSame("INDEPENDENT_B\n\nGENERAL", $message->fresh()->content);
    }
}
