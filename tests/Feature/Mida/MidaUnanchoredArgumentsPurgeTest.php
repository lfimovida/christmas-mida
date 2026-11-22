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

    /**
     * LF-101119 — the erasure looks for the person's full name in every
     * unanchored tool call. A namesake keeps their receipts only on proof: the
     * name is a `*name` argument whose own NIF/email/phone are someone else's.
     * The person's own call, or one that only says the name, is still erased.
     */
    public function test_a_namesakes_tool_call_with_other_identifiers_is_not_erased(): void
    {
        $user = $this->staff('CEO', 'homonym-query@synthetic.test');
        $service = app(MidaToolEvidence::class);
        $receipt = fn (array $args) => $service->capture('search_user_manual', $args, ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $own = $receipt(['query' => 'Synthetic Same Name', 'nif' => '245678913']);
        $ownPhone = $receipt(['query' => 'Synthetic Same Name', 'phone' => '+351 912 345 678']);
        $nameOnly = $receipt(['query' => 'Synthetic Same Name']);
        $namesake = $receipt(['name' => 'Synthetic Same Name', 'nif' => '298765432', 'email' => 'outra.pessoa@cliente.test']);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $messages = collect([$own, $ownPhone, $nameOnly, $namesake])->map(fn ($r) => $chat->messages()->create([
            'role' => 'assistant', 'content_format' => 'legacy', 'content' => 'DERIVED', 'tool_calls' => ['tool_evidence' => [$r]],
        ]));

        $plan = $service->argumentPurgePlan(['Synthetic Same Name'], ['245678913', 'synthetic.same@cliente.test', '912 345 678']);

        $this->assertEqualsCanonicalizing([$messages[0]->id, $messages[1]->id, $messages[2]->id], $plan['argument_message_ids']);
        $this->assertNotContains(hash('sha256', $namesake), $plan['argument_receipts']);

        // Without identifiers (nothing known) the name alone still decides, as before.
        $this->assertContains($messages[3]->id, $service->argumentPurgePlan(['Synthetic Same Name'])['argument_message_ids']);
    }

    public function test_the_process_number_matches_whatever_identifiers_the_call_carries(): void
    {
        $user = $this->staff('CEO', 'number-query@synthetic.test');
        $service = app(MidaToolEvidence::class);
        $receipt = $service->capture('search_user_manual', ['query' => 'LF-NUMBER-QUERY', 'nif' => '298765432'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'DERIVED', 'tool_calls' => ['tool_evidence' => [$receipt]]]);

        $plan = $service->argumentPurgePlan([], ['245678913'], ['LF-NUMBER-QUERY']);

        $this->assertSame([$message->id], $plan['argument_message_ids']);
    }

    public function test_the_credit_withdrawal_plan_keeps_a_namesakes_tool_call(): void
    {
        $user = $this->staff('CEO', 'credit-homonym@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-CREDIT-HOMONYM', 'Synthetic Credit Namesake', '245678913');
        $service = app(MidaToolEvidence::class);
        $mine = $service->capture('search_user_manual', ['query' => 'Synthetic Credit Namesake', 'nif' => '245678913'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $theirs = $service->capture('search_user_manual', ['name' => 'Synthetic Credit Namesake', 'nif' => '298765432'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $mineMessage = $chat->messages()->create(['role' => 'assistant', 'content' => 'MINE', 'tool_calls' => ['tool_evidence' => [$mine]]]);
        $theirsMessage = $chat->messages()->create(['role' => 'assistant', 'content' => 'THEIRS', 'tool_calls' => ['tool_evidence' => [$theirs]]]);

        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal);

        $this->assertContains($mineMessage->id, $plan['argument_message_ids']);
        $this->assertNotContains($theirsMessage->id, $plan['argument_message_ids']);
    }

    /**
     * LF-101119 (a2 MED-1) — proof is per field group: another person's
     * identifier elsewhere in the call, a number in free text, or a group with
     * no identifiers proves nothing, so the person's own calls are erased.
     */
    public function test_only_the_names_own_field_group_can_prove_a_namesake(): void
    {
        $user = $this->staff('CEO', 'homonym-groups@synthetic.test');
        $service = app(MidaToolEvidence::class);
        $receipt = fn (array $args) => $service->capture('search_user_manual', $args, ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $erased = [
            $receipt(['owner_name' => 'Ana Synthetic Silva', 'buyer_name' => 'Rui Other', 'buyer_nif' => '298765432']),
            $receipt(['client_name' => 'Ana Synthetic Silva', 'second_holder_phone' => '913000111']),
            $receipt(['name' => 'Ana Synthetic Silva', 'policy_number' => '501234567']),
            $receipt(['client_name' => 'Ana Synthetic Silva', 'house_price' => '1234567.89']),
            $receipt(['query' => 'Ana Synthetic Silva CC 12345678 9 ZZ4']),
            $receipt(['query' => 'Ana Synthetic Silva', 'nif' => '298765432']),
            $receipt(['name' => 'Ana Synthetic Silva', 'nif' => '298765432', 'note' => 'ligar à Ana Synthetic Silva']),
            $receipt(['client_name' => 'Ana Synthetic Silva', 'client_nif' => '298765432', 'client_phone' => '+351 912 345 678']),
            $receipt(['name' => 'Ana Synthetic Silva e Rui', 'nif' => '298765432']),
            // a1/a2 delta LOWs: a phone/email alone is no proof; her own identifier elsewhere vetoes.
            $receipt(['client_name' => 'Ana Synthetic Silva', 'client_email' => 'outra@cliente.test']),
            $receipt(['buyer_name' => 'Ana Synthetic Silva', 'buyer_phone' => '00351 913 000 111']),
            $receipt(['owner_name' => 'Ana Synthetic Silva', 'owner_nif' => '298765432', 'client_email' => 'Ana.Synthetic@cliente.test']),
            $receipt(['name' => 'Ana Synthetic Silva', 'nif' => '298765432', 'notes' => 'ligar para o 912 345 678']),
            // a1 delta LOW (t3z): her NIF glued to another digit still vetoes.
            $receipt(['name' => 'Ana Synthetic Silva', 'nif' => '298765432', 'notes' => 'NIF 245678913 2 vias']),
            $receipt(['name' => 'Ana Synthetic Silva', 'nif' => '298765432', 'notes' => 'enviar a xana.synthetic@cliente.test']),
        ];
        $kept = [
            $receipt(['owner_name' => 'Ana Synthetic Silva', 'owner_nif' => '298765432']),
            $receipt(['client_name' => 'ana  synthetic silva', 'client_nif' => '298 765 432', 'client_email' => 'outra@cliente.test']),
            $receipt(['buyer_name' => 'Ana Synthetic Silva', 'buyer_taxpayer_number' => '298765432', 'buyer_phone' => '913000111']),
        ];
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $message = fn (string $r) => $chat->messages()->create(['role' => 'assistant', 'content' => 'DERIVED', 'tool_calls' => ['tool_evidence' => [$r]]])->id;
        $erasedIds = array_map($message, $erased);
        $keptIds = array_map($message, $kept);

        $plan = $service->argumentPurgePlan(['Ana Synthetic Silva'], ['245678913', 'ana.synthetic@cliente.test', '00351912345678']);

        $this->assertEqualsCanonicalizing($erasedIds, $plan['argument_message_ids']);
        foreach ($keptIds as $id) {
            $this->assertNotContains($id, $plan['argument_message_ids']);
        }
    }

    /** LF-101119 (a2 LOW-1) — a phone stored as 00351… still identifies the person. */
    public function test_a_phone_stored_with_00351_is_still_the_persons(): void
    {
        $user = $this->staff('CEO', 'homonym-00351@synthetic.test');
        $service = app(MidaToolEvidence::class);
        $own = $service->capture('search_user_manual', ['name' => 'Ana Synthetic Silva', 'phone' => '+351 912 345 678'], ['ok' => true, 'content' => '{"passages":[]}'], $user, $service->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $id = $chat->messages()->create(['role' => 'assistant', 'content' => 'DERIVED', 'tool_calls' => ['tool_evidence' => [$own]]])->id;

        $this->assertSame([$id], $service->argumentPurgePlan(['Ana Synthetic Silva'], ['00351912345678'])['argument_message_ids']);
    }
}
