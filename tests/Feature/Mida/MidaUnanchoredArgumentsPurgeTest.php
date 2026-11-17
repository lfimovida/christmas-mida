<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaToolEvidence;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaUnanchoredArgumentsPurgeTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
    }

    public function test_empty_search_ciphertext_is_discovered_and_physically_erased_without_losing_an_independent_fragment(): void
    {
        $user = $this->staff('CEO', 'unanchored-query@synthetic.test');
        $service = app(MidaToolEvidence::class);
        $target = $service->capture('search_user_manual', ['query' => 'Synthetic Target Fullname'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $independent = $service->capture('search_user_manual', ['query' => 'Synthetic Different Holder'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments', 'tool_calls' => ['tool_evidence' => [$target, $independent]]]);
        $store = app(MidaFragmentStore::class);
        $this->assertSame(2, $store->write($message, [
            ['content' => 'TARGET_QUERY_DERIVED', 'tool_evidence' => [$target]],
            ['content' => 'INDEPENDENT_DERIVED', 'tool_evidence' => [$independent]],
        ], $user, []));

        $plan = $service->argumentPurgePlan(['Synthetic Target Fullname']);
        $this->assertSame([$message->id], $plan['argument_message_ids']);
        $this->assertSame([hash('sha256', $target)], $plan['argument_receipts']);
        $this->assertStringNotContainsString('Fullname', json_encode($plan));
        $service->purgeArguments($plan['argument_message_ids'], $plan['argument_receipts']);
        $service->purgeArguments($plan['argument_message_ids'], $plan['argument_receipts']);

        $this->assertSame('INDEPENDENT_DERIVED', $message->fresh()->content);
        $this->assertStringNotContainsString($target, json_encode($message->fresh()->tool_calls));
        $this->assertStringContainsString('Different Holder', Crypt::decryptString($message->fresh()->tool_calls['tool_evidence'][0]));
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'TARGET_QUERY_DERIVED']);
    }

    public function test_pending_argument_erasure_revokes_a_source_free_receipt_before_physical_cleanup(): void
    {
        $user = $this->staff('CEO', 'pending-query@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PENDING-QUERY', 'Synthetic Pending Holder');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'Synthetic Pending Holder'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $this->assertTrue($service->valid([$receipt], $user));

        app(MidaFragmentStore::class)->beginWithdrawal($proposal->id, ['argument_receipts' => [hash('sha256', $receipt)]]);

        $this->assertFalse($service->valid([$receipt], $user));
    }

    public function test_compatible_fragment_provenance_inherits_the_global_receipt_during_erasure(): void
    {
        $user = $this->staff('CEO', 'compatible-query@synthetic.test');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'Synthetic Compatible Holder'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        app(MidaFragmentStore::class)->write($message, [['content' => 'INHERITED_PRIVATE_QUERY', 'tool_evidence' => [$receipt]]], $user, []);
        $metadata = $message->fresh()->tool_calls;
        unset($metadata['fragment_sources'][0]['tool_evidence']);
        DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($metadata)]);

        $plan = $service->argumentPurgePlan(['Synthetic Compatible Holder']);
        $service->purgeArguments($plan['argument_message_ids'], $plan['argument_receipts']);

        $this->assertSame('Removido', $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'state' => 'active']);
        $this->assertStringNotContainsString($receipt, json_encode($message->fresh()->tool_calls));
    }

    public function test_the_durable_process_plan_cleans_an_empty_search_from_another_owner(): void
    {
        $first = $this->staff('CEO', 'argument-first@synthetic.test');
        $second = $this->staff('CEO', 'argument-second@synthetic.test');
        [$proposal] = $this->creditProcess($second, 'LF-ARGUMENT-PLAN', 'Synthetic Argument Holder');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'Synthetic Argument Holder'], ['ok' => true, 'content' => '{"passages":[]}'], $first, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $first->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'legacy', 'content' => 'EMPTY_QUERY_DERIVED', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $linkedChat = MidaConversation::create(['user_id' => $second->id, 'title' => 'Consulta de processos']);
        $linked = $linkedChat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $store->write($linked, [['proposal_id' => $proposal->id, 'content' => 'LINKED_PRIVATE']], $second, $store->snapshot([$proposal->id], $second));
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $this->assertContains($message->id, $plan['argument_message_ids']);
        $store->beginWithdrawal($proposal->id, $plan);

        $this->assertTrue($store->retryWithdrawalPurge($proposal->id));

        $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content' => 'Removido', 'tool_calls' => null]);
        $this->assertDatabaseMissing('mida_message_fragments', ['proposal_id' => $proposal->id, 'state' => 'active']);
    }

    public function test_clearing_the_completed_plan_never_reauthorizes_an_old_unanchored_receipt(): void
    {
        $user = $this->staff('CEO', 'completed-query@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-COMPLETED-QUERY', 'Synthetic Completed Holder');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'Synthetic Completed Holder'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $store = app(MidaFragmentStore::class);
        $token = $store->beginWithdrawal($proposal->id, ['argument_receipts' => [hash('sha256', $receipt)]]);
        // This is the persisted state after successful cleanup/commit. The
        // physical plan is gone; a new provider turn still cannot reuse its receipt.
        DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)
            ->update(['pending_erasure' => null, 'version' => $token + 1]);
        app()->instance(MidaFragmentStore::class, new MidaFragmentStore);

        $this->assertFalse($service->valid([$receipt], $user));
        $this->assertContains(hash('sha256', $receipt), app(MidaFragmentStore::class)->pendingWithdrawalReceiptHashes());
        $this->assertSame([hash('sha256', $receipt)], json_decode(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')
            ->where('proposal_id', $proposal->id)->value('revoked_receipts'), true));
    }

    public function test_retry_discovers_a_receipt_copy_written_after_the_original_plan(): void
    {
        $first = $this->staff('CEO', 'late-copy-first@synthetic.test');
        $second = $this->staff('CEO', 'late-copy-second@synthetic.test');
        [$proposal] = $this->creditProcess($second, 'LF-LATE-COPY', 'Synthetic Late Holder');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'Synthetic Late Holder'], ['ok' => true, 'content' => '{"passages":[]}'], $first, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $first->id, 'title' => 'Nova conversa']);
        $original = $chat->messages()->create(['role' => 'assistant', 'content' => 'ORIGINAL_QUERY_BYTES', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $store = app(MidaFragmentStore::class);
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $store->beginWithdrawal($proposal->id, $plan);
        $late = $chat->messages()->create(['role' => 'assistant', 'content' => 'LATE_COPY_BYTES', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $this->assertNotContains($late->id, $plan['argument_message_ids']);

        $this->assertTrue($store->retryWithdrawalPurge($proposal->id));

        $this->assertDatabaseHas('mida_messages', ['id' => $original->id, 'content' => 'Removido', 'tool_calls' => null]);
        $this->assertDatabaseHas('mida_messages', ['id' => $late->id, 'content' => 'Removido', 'tool_calls' => null]);
    }

    public function test_source_change_erasure_keeps_receipt_revoked_but_unchanged_rollback_does_not(): void
    {
        $user = $this->staff('CEO', 'holder-query@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-HOLDER-QUERY', 'Synthetic Holder Query');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'Synthetic Holder Query'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'HOLDER_QUERY_BYTES', 'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $store = app(MidaFragmentStore::class);
        $token = $store->beginErasure($proposal, null, false);
        $store->rollbackErasure($proposal->id, $token);
        $this->assertTrue($service->valid([$receipt], $user));
        $token = $store->beginErasure($proposal, null, false);
        $proposal->update(['number' => 'LF-HOLDER-QUERY-CHANGED']);

        $store->rollbackErasure($proposal->id, $token);

        $this->assertFalse($service->valid([$receipt], $user));
        $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content' => 'Removido', 'tool_calls' => null]);
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->value('pending_erasure'));
    }
}
