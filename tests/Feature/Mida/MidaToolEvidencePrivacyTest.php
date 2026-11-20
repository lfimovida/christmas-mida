<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\ManualArticle;
use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use App\Services\Mida\MidaToolEvidence;
use App\Services\Mida\MidaToolRegistry;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaToolEvidencePrivacyTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_a_preview_cannot_bind_old_private_bytes_to_a_newer_source_state(): void
    {
        $user = $this->staff('CEO', 'preview-evidence@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PREVIEW-BEFORE', 'Synthetic Preview Holder');
        $registry = app(MidaToolRegistry::class);
        $args = ['process_id' => $proposal->id, 'note' => 'SYNTHETIC_PRIVATE_NOTE', 'dry_run' => true];
        $old = $registry->execute('add_process_note', $args, $user);
        $this->assertTrue($old['ok']);
        $proposal->update(['number' => 'LF-PREVIEW-AFTER']);

        $receipt = app(MidaToolEvidence::class)->capture('add_process_note', $args, $old, $user);

        $this->assertFalse(app(MidaToolEvidence::class)->valid([$receipt], $user));
    }

    public function test_manual_receipts_keep_the_stamp_from_before_the_read_including_a_change_during_capture(): void
    {
        $user = $this->staff('CEO', 'manual-evidence@synthetic.test');
        $article = ManualArticle::create([
            'slug' => 'synthetic-manual-evidence', 'title' => 'Synthetic manual', 'category' => 'general',
            'body' => 'OLD_PRIVATE_MANUAL', 'status' => 'published', 'include_in_mida' => true,
        ]);
        $service = app(MidaToolEvidence::class);
        $beforeRead = $service->manualStamp();
        $oldResult = ['ok' => true, 'content' => '{"passages":[{"text":"OLD_PRIVATE_MANUAL"}]}'];
        $article->update(['body' => 'REVISED_MANUAL', 'include_in_mida' => false]);

        $receipt = $service->capture('search_user_manual', ['query' => 'Como funciona?'], $oldResult, $user, $beforeRead);

        $this->assertFalse($service->valid([$receipt], $user));
        Http::assertNothingSent();
    }

    public function test_purge_removes_encrypted_private_arguments_and_preserves_an_independent_process_fragment(): void
    {
        $user = $this->staff('CEO', 'receipt-purge@synthetic.test');
        [$a] = $this->creditProcess($user, 'LF-RECEIPT-A', 'Synthetic Receipt Alpha');
        [$b] = $this->creditProcess($user, 'LF-RECEIPT-B', 'Synthetic Receipt Beta');
        $store = app(MidaFragmentStore::class);
        $snapshots = $store->snapshot([$a->id, $b->id], $user);
        $result = app(MidaToolRegistry::class)->executeForChat('add_process_note', [
            'process_id' => $a->id, 'note' => 'PRIVATE_ARGUMENT_TO_ERASE', 'dry_run' => true,
        ], $user);
        $this->assertTrue($result['ok']);
        $receipt = $result['tool_evidence'];
        $this->assertStringContainsString('PRIVATE_ARGUMENT_TO_ERASE', Crypt::decryptString($receipt));
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Consulta de processos']);
        $answer = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments', 'content' => null,
            'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $this->assertSame(2, $store->write($answer, [
            ['proposal_id' => $a->id, 'content' => 'PRIVATE_FRAGMENT_A', 'tool_evidence' => [$receipt]],
            ['proposal_id' => $b->id, 'content' => 'INDEPENDENT_FRAGMENT_B', 'tool_evidence' => []],
        ], $user, $snapshots));

        $store->purge($a->id);

        $this->assertSame('INDEPENDENT_FRAGMENT_B', $answer->fresh()->content);
        $meta = $answer->fresh()->tool_calls;
        $this->assertNotContains($receipt, $meta['tool_evidence']);
        foreach ($meta['fragment_sources'] as $source) {
            $this->assertNotContains($receipt, $source['tool_evidence'] ?? []);
        }
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_FRAGMENT_A']);
    }

    public function test_collection_rows_survive_independently_and_deleted_rows_cannot_resurrect(): void
    {
        $user = $this->staff('CEO', 'row-evidence@synthetic.test');
        [$a] = $this->creditProcess($user, 'LF-ROW-A', 'Synthetic Row Alpha');
        [$b] = $this->creditProcess($user, 'LF-ROW-B', 'Synthetic Row Beta');
        $leadA = Lead::create(['source' => 'manual', 'name' => 'PRIVATE_LEAD_ALPHA', 'interest' => 'financiamento', 'proposal_id' => $a->id]);
        $leadB = Lead::create(['source' => 'manual', 'name' => 'PRIVATE_LEAD_BETA', 'interest' => 'financiamento', 'proposal_id' => $b->id]);
        $provider = (new MidaFakeProvider)->willCallTool('list_leads', ['limit' => 10])->willAnswer('MIXED_LEAD_SYNTHESIS');
        $this->app->instance(MidaProvider::class, $provider);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $answer = app(MidaChatService::class)->send($chat, $user, 'Lista as leads atuais.');
        $this->assertStringContainsString('PRIVATE_LEAD_ALPHA', $answer->content);
        $this->assertStringContainsString('PRIVATE_LEAD_BETA', $answer->content);

        RgpdConsentWithdrawalService::applyMidaPurgePlan($a->id, [
            'message_ids' => [$answer->id], 'title_ids' => [], 'memory_ids' => [], 'lead_ids' => [$leadA->id],
        ]);

        $this->assertStringContainsString('PRIVATE_LEAD_BETA', $answer->fresh()->content);
        $this->assertStringNotContainsString('PRIVATE_LEAD_ALPHA', $answer->fresh()->content);
        $this->assertStringNotContainsString('MIXED_LEAD_SYNTHESIS', $answer->fresh()->content);
        $oldAttributes = $leadB->getAttributes();
        $leadB->delete();
        $this->assertSame('Removido', $answer->fresh()->content);
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('mida_message_fragments')->where('content', 'like', '%PRIVATE_LEAD_BETA%')->exists());
        \Illuminate\Support\Facades\DB::table('leads')->insert($oldAttributes);
        $this->assertSame('Removido', $answer->fresh()->content, 'Restoring a source never restores erased bytes.');
    }

    public function test_page_permissions_can_remove_a_tool_even_when_its_role_is_eligible(): void
    {
        $user = $this->staff('CEO', 'page-evidence@synthetic.test');
        $registry = app(MidaToolRegistry::class);
        $this->assertTrue($registry->mayUseTool('get_policy', $user));
        $user->can_access_insurance = false;
        $this->assertFalse($registry->mayUseTool('get_policy', $user));
        $this->assertFalse($registry->mayUseTool('cancel_policy', $user));
        $this->assertFalse($registry->mayUseTool('start_insurance_proposal', $user));
        $this->assertFalse($registry->mayUseTool('get_policy_risk_counts', $user));
        $this->assertTrue($registry->mayUseTool('search_product_docs', $user), 'General product documents do not require the insurance wizard.');
        $this->assertTrue($registry->mayUseTool('get_wallet_status', $user), 'The platform exposes commission/wallet figures independently of the insurance wizard.');
        $this->assertTrue($registry->mayUseTool('get_process', $user));
    }

    public function test_forget_does_not_copy_receipts_from_the_superseded_prompt(): void
    {
        $user = $this->staff('CEO', 'forget-prompt-receipt@synthetic.test');
        app(MidaMemoryService::class)->remember($user, 'presentation', 'Responde com frases curtas');
        $memory = MidaMemory::where('user_id', $user->id)->firstOrFail();
        $store = app(MidaFragmentStore::class);
        $versions = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
        $evidence = app(MidaToolEvidence::class);
        $receipt = $evidence->capture('search_user_manual', ['query' => 'PRIVATE_ARGUMENT_FROM_FORGOTTEN_MEMORY'],
            ['ok' => true, 'content' => '{"passages":[]}'], $user, $evidence->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $store->legacyTurn($chat, $user, 'OLD_MEMORY_QUESTION', 'OLD_MEMORY_ANSWER', 0, $versions, [$receipt]);
        $provider = (new MidaFakeProvider)->willCallTool('forget', ['key' => 'presentation'])->willAnswer('FORGET_CONFIRMED');
        $this->app->instance(MidaProvider::class, $provider);

        $answer = app(MidaChatService::class)->send($chat, $user, 'Esquece a minha preferência de apresentação.');

        // LF-100935: a forget the user asked for is confirmed by the server.
        $this->assertSame("Esqueci essa preferência.\n\nFORGET_CONFIRMED", $answer->content);
        $this->assertNotContains($receipt, $answer->tool_calls['tool_evidence'] ?? []);
        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $this->assertStringNotContainsString('OLD_MEMORY_ANSWER', json_encode($provider->request(1)));
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('mida_messages')->where('tool_calls', 'like', '%'.$receipt.'%')->exists());
    }

    public function test_forget_erases_encrypted_arguments_from_memory_derived_fragments(): void
    {
        $user = $this->staff('CEO', 'memory-receipt@synthetic.test');
        app(MidaMemoryService::class)->remember($user, 'presentation', 'Responde com frases curtas');
        $memory = MidaMemory::where('user_id', $user->id)->firstOrFail();
        $store = app(MidaFragmentStore::class);
        $versions = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
        $evidence = app(MidaToolEvidence::class);
        $receipt = $evidence->capture('search_user_manual', ['query' => 'PRIVATE_MEMORY_DERIVED_ARGUMENT'],
            ['ok' => true, 'content' => '{"passages":[]}'], $user, $evidence->manualStamp());
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $answer = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments', 'content' => null,
            'tool_calls' => ['tool_evidence' => [$receipt]]]);
        $this->assertSame(2, $store->write($answer, [
            ['content' => 'MEMORY_DERIVED_BYTES', 'memory_versions' => $versions, 'tool_evidence' => [$receipt]],
            ['content' => 'INDEPENDENT_GENERAL_BYTES', 'tool_evidence' => []],
        ], $user, []));

        $store->mutateMemories([$memory->id], fn () => $memory->delete());

        $this->assertSame('INDEPENDENT_GENERAL_BYTES', $answer->fresh()->content);
        $meta = $answer->fresh()->tool_calls;
        $this->assertNotContains($receipt, $meta['tool_evidence']);
        foreach ($meta['fragment_sources'] as $source) {
            $this->assertNotContains($receipt, $source['tool_evidence'] ?? []);
        }
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'MEMORY_DERIVED_BYTES']);
    }

    public function test_a_later_converted_lead_is_erased_without_erasing_an_independent_row(): void
    {
        $user = $this->staff('CEO', 'converted-receipt@synthetic.test');
        $lead = Lead::create(['source' => 'manual', 'name' => 'PRIVATE_UNCONVERTED_LEAD', 'interest' => 'financiamento']);
        $other = Lead::create(['source' => 'manual', 'name' => 'INDEPENDENT_UNCONVERTED_LEAD', 'interest' => 'financiamento']);
        $provider = (new MidaFakeProvider)->willCallTool('list_leads', [])->willAnswer('MIXED_UNCONVERTED_SYNTHESIS');
        $this->app->instance(MidaProvider::class, $provider);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $answer = app(MidaChatService::class)->send($chat, $user, 'Lista as leads.');
        [$proposal] = $this->creditProcess($user, 'LF-LATER-CONVERTED', 'Synthetic Converted Holder');
        $lead->update(['proposal_id' => $proposal->id]);
        // Use the real plan discovery before deleting the newly attached source.
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $this->assertContains($lead->id, $plan['lead_ids']);
        $this->assertContains($answer->id, $plan['message_ids']);

        RgpdConsentWithdrawalService::applyMidaPurgePlan($proposal->id, $plan);

        $this->assertStringNotContainsString('PRIVATE_UNCONVERTED_LEAD', $answer->fresh()->content);
        $this->assertStringNotContainsString('MIXED_UNCONVERTED_SYNTHESIS', $answer->fresh()->content);
        $this->assertStringContainsString('INDEPENDENT_UNCONVERTED_LEAD', $answer->fresh()->content);
        $this->assertDatabaseHas('leads', ['id' => $other->id]);
    }

    public static function deliveryModes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('deliveryModes')]
    public function test_revoked_prompt_cannot_start_an_external_search_with_private_arguments(bool $stream): void
    {
        $user = $this->staff('CEO', 'revoked-search@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-REVOKED-SEARCH', 'Synthetic Search Holder');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $first = (new MidaFakeProvider)->willCallTool('get_process', ['id' => $proposal->id])->willAnswer('PRIVATE_PROCESS_CONTEXT');
        $this->app->instance(MidaProvider::class, $first);
        app(MidaChatService::class)->send($chat, $user, 'Consulta o processo.');

        $provider = new class(fn () => app(MidaFragmentStore::class)->purge($proposal->id)) extends MidaFakeProvider
        {
            public function __construct(private \Closure $revoke) {}

            public function chat(array $messages, array $tools = []): array
            {
                ($this->revoke)();

                return parent::chat($messages, $tools);
            }
        };
        $provider->willCallTool('search_user_manual', ['query' => 'PRIVATE_ARGUMENT_FROM_REVOKED_PROCESS']);
        $this->app->instance(MidaProvider::class, $provider);
        $registry = \Mockery::mock(app(MidaToolRegistry::class))->makePartial();
        $registry->shouldNotReceive('executeForChat');
        $this->app->instance(MidaToolRegistry::class, $registry);
        $rejected = false;
        try {
            $service = app(MidaChatService::class);
            $stream ? $service->stream($chat, $user, 'Explica esse processo.', static fn () => null)
                : $service->send($chat, $user, 'Explica esse processo.');
        } catch (\RuntimeException $exception) {
            $rejected = true;
            $this->assertStringNotContainsString('PRIVATE_ARGUMENT', $exception->getMessage());
        }

        $this->assertTrue($rejected);
        $this->assertSame(1, $provider->turns());
        $this->assertStringContainsString('PRIVATE_PROCESS_CONTEXT', json_encode($provider->request(0)));
        Http::assertNothingSent();
    }
}
