<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\MidaTestDatabase;
use Tests\TestCase;

class MidaIntegrationPrimaryFenceTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        config(['database.connections.primary_fence_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'primary_fence_peer'])]);
        DB::purge('primary_fence_peer');
    }

    protected function tearDown(): void
    {
        try {
            DB::disconnect('primary_fence_peer');
            DB::disconnect('mida_lifecycle_gate');
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    private function scenario(): array
    {
        $owner = $this->staff('CEO', 'primary-fence@synthetic.test');
        [$proposal, , $consent] = $this->creditProcess($owner, 'LF-PRIMARY-FENCE', 'Synthetic Fence Holder');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $versions = $store->snapshot([$proposal->id], $owner);
        $this->assertSame(1, $store->write($message, [['proposal_id' => $proposal->id, 'content' => 'SYNTHETIC_PRIMARY_FENCE']], $owner, $versions));

        return [$owner, $proposal, $consent, $chat, $message, $store, $versions];
    }

    private function commitPrimaryDecision($proposal, $consent, array $plan): void
    {
        $peer = DB::connection('primary_fence_peer');
        $this->assertNotSame(DB::connection()->getPdo(), $peer->getPdo());
        // Reproduce the deliberate F01 boundary: the primary legal decision is
        // committed, but no auxiliary gate publication or physical purge ran.
        $peer->transaction(function () use ($peer, $proposal, $consent, $plan): void {
            $peer->table('rgpd_withdrawal_erasures')->insert([
                'proposal_id' => $proposal->id, 'consent_id' => $consent->id,
                'mida_plan' => json_encode($plan, JSON_THROW_ON_ERROR),
                'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $peer->table('proposal_rgpd_consents')->where('id', $consent->id)->update(['rejected_at' => now()]);
            $peer->table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);
        });
    }

    public function test_materialized_batch_cannot_escape_after_primary_commit_before_gate_publication(): void
    {
        [$owner, $proposal, $consent, $chat, $message, $store] = $this->scenario();
        $messages = $chat->messages()->get();
        $plan = ['message_ids' => [$message->id], 'memory_ids' => [], 'lead_ids' => [], 'argument_receipts' => []];
        $gate = $store->lifecycleConnection();
        $original = $gate->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->first();
        $calls = 0;
        try {
            $store->readMessages($messages, function () use ($messages, $proposal, $consent, $plan, &$calls): string {
                $calls++;
                $captured = $messages->first()->content;
                $this->assertSame('SYNTHETIC_PRIMARY_FENCE', $captured);
                $this->commitPrimaryDecision($proposal, $consent, $plan);

                return $captured;
            }, $owner);
            $this->fail('Private bytes materialized before a primary withdrawal commit must never leave the batch.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('O contexto da Mida deixou de estar disponível.', $exception->getMessage());
        }
        $this->assertSame(1, $calls, 'A batch callback must not be repeated after its epoch changed.');
        $current = $gate->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->first();
        $this->assertSame($original->version, $current->version);
        $this->assertFalse((bool) $current->revoked);
        $this->assertNull($current->pending_erasure);
        $this->assertSame('Removido', $message->fresh()->content);
        $this->assertDatabaseHas('rgpd_withdrawal_erasures', ['proposal_id' => $proposal->id]);
    }

    public function test_failed_batch_preparation_does_not_cache_a_negative_withdrawal_lookup(): void
    {
        [$owner, $proposal, $consent, $chat, $message, $store] = $this->scenario();
        $messages = $chat->messages()->get();
        $interrupt = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$interrupt): void {
            if ($interrupt && str_starts_with($sql, 'select * from `users`')) {
                $interrupt = false;
                throw new \RuntimeException('Synthetic batch preparation failure');
            }
        });
        try {
            $store->readMessages($messages, fn () => $this->fail('A failed preparation must not deliver content.'), $owner);
            $this->fail('The synthetic preparation failure was not reached.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic batch preparation failure', $exception->getMessage());
        }
        $this->commitPrimaryDecision($proposal, $consent, ['message_ids' => [$message->id], 'memory_ids' => []]);
        $this->assertContains((int) $proposal->id, $store->withdrawnProcessIds([$proposal->id]));
        $this->assertSame('Removido', $message->fresh()->content);
        $this->assertFalse($store->isReadingMessage($message->id));
    }

    public function test_tool_and_process_guards_see_primary_discovery_without_auxiliary_publication(): void
    {
        [$owner, $proposal, $consent, , $message, $store, $versions] = $this->scenario();
        $receiptHash = hash('sha256', 'synthetic-primary-fence-receipt');
        $plan = ['message_ids' => [$message->id], 'memory_ids' => [], 'lead_ids' => [987654321], 'argument_receipts' => [$receiptHash]];
        $this->commitPrimaryDecision($proposal, $consent, $plan);
        $this->assertContains((int) $proposal->id, $store->withdrawnProcessIds([$proposal->id]));
        $this->assertFalse($store->processVersionsCurrent($versions));
        $this->assertContains(987654321, $store->pendingWithdrawalLeadIds());
        $this->assertContains($receiptHash, $store->pendingWithdrawalReceiptHashes());
        $this->assertNull($store->lifecycleConnection()->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->value('pending_erasure'));
        $this->assertSame('Removido', $message->fresh()->content);
        $this->assertFalse($store->isReadingMessage($message->id));
    }
}
