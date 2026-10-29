<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaUnprovenHistoryTest extends TestCase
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

    public function test_opaque_legacy_is_quarantined_without_destroying_bytes_or_sending_them_to_the_provider(): void
    {
        $owner = $this->staff('CEO', 'opaque-quarantine@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $opaque = $chat->messages()->create(['role' => 'assistant', 'content' => 'OPAQUE_PRIVATE_SENTINEL']);
        $known = $chat->messages()->create([
            'role' => 'assistant', 'content' => 'KNOWN_GENERAL_SENTINEL',
            'tool_calls' => ['memory_ids' => [], 'memory_versions' => []],
        ]);
        $this->assertSame('Removido', $opaque->content);
        $this->assertSame('KNOWN_GENERAL_SENTINEL', $known->content);
        $provider = (new MidaFakeProvider)->willAnswer('GENERAL_ANSWER');
        $this->app->instance(MidaProvider::class, $provider);

        app(MidaChatService::class)->send($chat, $owner, 'Como funciona uma lead?');

        $request = json_encode($provider->request(0), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('OPAQUE_PRIVATE_SENTINEL', $request);
        $this->assertStringContainsString('KNOWN_GENERAL_SENTINEL', $request);
        $this->assertDatabaseHas('mida_messages', ['id' => $opaque->id, 'content' => 'OPAQUE_PRIVATE_SENTINEL']);
    }

    public function test_legacy_memory_ids_without_versions_never_authorize_private_history_even_during_pending_erasure(): void
    {
        $owner = $this->staff('CEO', 'unversioned-memory@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-UNVERSIONED-MEMORY', 'Synthetic Unversioned Holder');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $memoryResult = app(MidaMemoryService::class)->remember($owner, 'style', 'Respostas curtas.');
        $this->assertTrue($memoryResult['ok']);
        $memory = $memoryResult['memory'];
        $message = $chat->messages()->create([
            'role' => 'assistant', 'content' => 'UNVERSIONED_MEMORY_PRIVATE',
            'tool_calls' => ['memory_ids' => [$memory->id]],
        ]);
        $store = app(MidaFragmentStore::class);
        $this->assertSame('Removido', $message->content);
        $this->assertFalse($store->legacyVisible($message->id, []));
        $token = $store->beginErasure($proposal, [
            'message_ids' => [], 'title_ids' => [], 'memory_ids' => [$memory->id],
        ], false);
        try {
            $this->assertSame('Removido', $message->content);
            $this->assertSame([$memory->id => 0], $store->memorySnapshot([$memory->only(['id', 'key', 'value'])], $owner));
            $this->assertFalse($store->legacyVisible($message->id, []));
            $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content' => 'UNVERSIONED_MEMORY_PRIVATE']);
        } finally {
            $store->rollbackErasure($proposal->id, $token);
        }
    }

    public function test_opaque_history_masks_its_title_without_destroying_the_stored_title(): void
    {
        $owner = $this->staff('CEO', 'opaque-title@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'OPAQUE_PRIVATE_TITLE']);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'OPAQUE_PRIVATE_BODY']);

        $this->assertSame('Conversa MIDA', $chat->title);
        $this->assertSame('Conversa MIDA', $chat->toArray()['title']);
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id, 'title' => 'OPAQUE_PRIVATE_TITLE']);
        $this->assertDatabaseHas('mida_messages', ['conversation_id' => $chat->id, 'content' => 'OPAQUE_PRIVATE_BODY']);

        $general = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Título geral comprovado']);
        $general->messages()->create([
            'role' => 'assistant', 'content' => 'KNOWN_GENERAL',
            'tool_calls' => ['memory_ids' => [], 'memory_versions' => []],
        ]);
        $this->assertSame('Título geral comprovado', $general->title);
        $this->assertDatabaseHas('mida_conversations', ['id' => $general->id, 'title' => 'Título geral comprovado']);
    }

    public function test_recall_cannot_establish_trust_for_raw_legacy_memories_but_a_validated_write_can(): void
    {
        $owner = $this->staff('CEO', 'unproven-recall@synthetic.test');
        $legacy = MidaMemory::create([
            'user_id' => $owner->id, 'key' => 'old_style', 'value' => 'LEGACY_MEMORY_SENTINEL', 'source' => 'stated',
        ]);
        $service = app(MidaMemoryService::class);
        $store = app(MidaFragmentStore::class);
        $this->assertTrue($service->all($owner)->isEmpty());
        $recalled = [];
        $this->assertSame('', $service->promptBlock($owner, $recalled));
        $this->assertSame([], $recalled);
        $this->assertSame([$legacy->id => 0], $store->memorySnapshot([$legacy->only(['id', 'key', 'value'])], $owner));
        $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $legacy->id)->first());
        $this->assertDatabaseHas('mida_memories', ['id' => $legacy->id, 'value' => 'LEGACY_MEMORY_SENTINEL']);

        $result = $service->remember($owner, 'style', 'Respostas curtas.');

        $this->assertTrue($result['ok']);
        $memory = $result['memory'];
        $state = DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->first();
        $this->assertNotNull($state);
        $this->assertSame(1, (int) $state->version);
        $this->assertFalse((bool) $state->revoked);
        $this->assertSame([$memory->id], $service->all($owner)->modelKeys());
        $this->assertSame([$memory->id => 1], $store->memorySnapshot([$memory->only(['id', 'key', 'value'])], $owner));
        $block = $service->promptBlock($owner, $recalled);
        $this->assertStringContainsString('Respostas curtas.', $block);
        $this->assertStringNotContainsString('LEGACY_MEMORY_SENTINEL', $block);
        $this->assertSame([$memory->id], array_column($recalled, 'id'));
    }

    public function test_a_prepared_fragment_cannot_restore_content_after_its_source_is_purged(): void
    {
        $owner = $this->staff('CEO', 'stale-fragment-read@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-STALE-FRAGMENT', 'Synthetic Fragment Holder');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $this->assertSame(1, $store->write($message, [
            ['proposal_id' => $proposal->id, 'content' => 'PREPARED_FRAGMENT_PRIVATE'],
        ], $owner, $store->snapshot([$proposal->id], $owner)));
        $stale = $message->fresh();
        $store->prepareMessages(new Collection([$stale]));
        $this->assertSame('PREPARED_FRAGMENT_PRIVATE', $stale->content);

        $store->purge($proposal->id);

        $this->assertSame('Removido', $stale->content);
        $this->assertSame('Removido', $stale->toArray()['content']);
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'PREPARED_FRAGMENT_PRIVATE']);
    }

    public function test_a_coordinated_batch_preserves_independent_sources_and_enforces_the_expected_owner(): void
    {
        $owner = $this->staff('CEO', 'batch-source-owner@synthetic.test');
        $other = $this->staff('CEO', 'batch-source-other@synthetic.test');
        [$a] = $this->creditProcess($owner, 'LF-BATCH-SOURCE-A', 'Synthetic Batch Alpha');
        [$b] = $this->creditProcess($owner, 'LF-BATCH-SOURCE-B', 'Synthetic Batch Beta');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $general = $chat->messages()->create([
            'role' => 'assistant', 'content' => 'KNOWN_INDEPENDENT_GENERAL',
            'tool_calls' => ['memory_ids' => [], 'memory_versions' => []],
        ]);
        $store = app(MidaFragmentStore::class);
        $store->write($message, [
            ['proposal_id' => $a->id, 'content' => 'PRIVATE_A'],
            ['proposal_id' => $b->id, 'content' => 'INDEPENDENT_B'],
        ], $owner, $store->snapshot([$a->id, $b->id], $owner));
        $store->purge($a->id);
        $messages = new Collection([$message, $general]);

        $captured = $store->readMessages($messages, fn () => $messages->pluck('content')->all(), $owner);

        $this->assertSame(['INDEPENDENT_B', 'KNOWN_INDEPENDENT_GENERAL'], $captured);
        $this->assertFalse($store->isReadingMessage($message->id));
        $called = false;
        try {
            $store->readMessages($messages, function () use (&$called): void {
                $called = true;
            }, $other);
            $this->fail('Another caller must not receive the owner\'s history.');
        } catch (\RuntimeException $exception) {
            $this->assertStringNotContainsString('INDEPENDENT_B', $exception->getMessage());
        }
        $this->assertFalse($called);
        $this->assertDatabaseHas('mida_message_fragments', ['message_id' => $message->id, 'content' => 'INDEPENDENT_B']);
    }
}
