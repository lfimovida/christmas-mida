<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaToolEvidence;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1913 — the real-estate counterpart of the lead purge. A tool result that
 * names real-estate processes (`real_estate_process_ids`) leaves a receipt, an
 * index on the message (tool_real_estate_ids) and write-action targets; the
 * purge of one process removes exactly what came from it and nothing else.
 */
class MidaRealEstatePurgeTest extends TestCase
{
    use MakesRealEstateProcesses, RefreshDatabase;

    private const OWNER_7 = 'SYNTHETIC_OWNER_SEVEN';

    private const OWNER_8 = 'SYNTHETIC_OWNER_EIGHT';

    public function test_a_receipt_and_the_message_index_carry_the_real_estate_ids(): void
    {
        $user = User::factory()->create();
        $receipt = $this->receipt($user, [7, 7, 0]);
        $evidence = app(MidaToolEvidence::class);

        $this->assertSame([7], $evidence->realEstateIds([$receipt]));
        $this->assertSame([], $evidence->withoutRealEstate([$receipt], [7]));
        $this->assertSame([$receipt], $evidence->withoutRealEstate([$receipt], [8]));
        $this->assertSame([], $evidence->withoutRealEstate(['not-a-receipt'], [8]), 'unreadable receipts fail closed');
    }

    public function test_the_purge_removes_only_what_came_from_that_process(): void
    {
        $user = User::factory()->create();
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Casa da Rua Sete']);
        $other = MidaConversation::create(['user_id' => $user->id, 'title' => 'Casa da Rua Oito']);
        $r7 = $this->receipt($user, [7]);
        $r8 = $this->receipt($user, [8]);

        // Fragments: position 0 came from process 7, position 1 from process 8.
        $mixed = $chat->messages()->create(['role' => 'assistant', 'content' => '', 'content_format' => 'fragments',
            'tool_calls' => $this->meta([$r7, $r8], [0 => [$r7], 1 => [$r8]])]);
        DB::table('mida_message_fragments')->insert([
            ['message_id' => $mixed->id, 'position' => 0, 'content' => self::OWNER_7, 'state' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['message_id' => $mixed->id, 'position' => 1, 'content' => self::OWNER_8, 'state' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Legacy text: indivisible.
        $legacy = $chat->messages()->create(['role' => 'assistant', 'content' => 'O proprietário é '.self::OWNER_7,
            'tool_calls' => $this->meta([$r7])]);
        // Another process only: untouched, title kept.
        $untouched = $other->messages()->create(['role' => 'assistant', 'content' => 'O proprietário é '.self::OWNER_8,
            'tool_calls' => $this->meta([$r8])]);

        $gate = app(MidaWriteGate::class);
        $pending7 = $gate->issue('add_process_note', [], $this->preview([7]), $user, $chat->id);
        $pending8 = $gate->issue('add_process_note', [], $this->preview([8]), $user, $other->id);
        $this->assertNotNull($pending7);
        $this->assertSame(1, DB::table('mida_write_action_targets')->where('kind', MidaWriteGate::TARGET_REAL_ESTATE)->where('target_id', 7)->count());

        $otherTitle = $other->fresh()->title;
        $this->assertSame(2, app(MidaFragmentStore::class)->purgeRealEstateEvidence([7]));

        $fragments = DB::table('mida_message_fragments')->where('message_id', $mixed->id)->orderBy('position')->get();
        $this->assertSame([null, self::OWNER_8], $fragments->pluck('content')->all());
        $this->assertSame(['purged', 'active'], $fragments->pluck('state')->all());
        $meta = json_decode((string) DB::table('mida_messages')->where('id', $mixed->id)->value('tool_calls'), true);
        $this->assertSame([8], $meta['tool_real_estate_ids']);
        $this->assertSame([], $meta['fragment_sources'][0]['tool_evidence']);

        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $legacy->id)->value('content'));
        $this->assertNull(DB::table('mida_messages')->where('id', $legacy->id)->value('tool_calls'));
        $this->assertSame('Removido', $chat->fresh()->title);

        $this->assertStringContainsString(self::OWNER_8, (string) DB::table('mida_messages')->where('id', $untouched->id)->value('content'));
        $this->assertSame($otherTitle, $other->fresh()->title);
        $this->assertNotSame('Removido', $otherTitle);

        // Nothing may be confirmed for process 7; process 8's preview stays.
        $this->assertFalse(DB::table('mida_write_actions')->where('id', $pending7['id'])->exists());
        $this->assertTrue(DB::table('mida_write_actions')->where('id', $pending8['id'])->exists());
        $this->assertSame(0, DB::table('mida_write_action_targets')->where('kind', MidaWriteGate::TARGET_REAL_ESTATE)->where('target_id', 7)->count());

        // A second run finds nothing more.
        $this->assertSame(0, app(MidaFragmentStore::class)->purgeRealEstateEvidence([7]));
        $this->assertSame(0, app(MidaFragmentStore::class)->purgeRealEstateEvidence([0, -3]));
    }

    public function test_a_fragment_message_without_partition_provenance_is_removed_whole(): void
    {
        $user = User::factory()->create();
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => '', 'content_format' => 'fragments',
            'tool_calls' => $this->meta([$this->receipt($user, [7])])]);
        DB::table('mida_message_fragments')->insert(['message_id' => $message->id, 'position' => 0, 'content' => self::OWNER_7,
            'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(1, app(MidaFragmentStore::class)->purgeRealEstateEvidence([7]));

        $this->assertNull(DB::table('mida_message_fragments')->where('message_id', $message->id)->value('content'));
        $this->assertSame('purged', DB::table('mida_message_fragments')->where('message_id', $message->id)->value('state'));
    }

    /** End to end: a real chat turn reads the house; the purge of its process finds that answer. */
    public function test_a_get_house_answer_is_indexed_by_the_chat_and_purged_with_the_process(): void
    {
        config(['services.mida.platform_actions_enabled' => true, 'process_email.enabled' => false]);
        Role::findOrCreate('RealEstateAgent', 'web');
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        $agent = User::factory()->create(['email_verified_at' => now()]);
        $agent->assignRole('RealEstateAgent');
        $house = $this->makeHouse(['title' => 'Moradia '.self::OWNER_7, 'status' => 'approved', 'is_active' => true, 'agent_id' => $agent->id]);
        $process = $this->makeProcess($agent, ['house_id' => $house->id]);
        $unrelated = $this->makeProcess($agent);

        $provider = (new MidaFakeProvider)->willCallTool('get_house', ['house_id' => $house->id])->willAnswer('A casa '.self::OWNER_7.' está aprovada.');
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($agent);
        $chat = MidaConversation::create(['user_id' => $agent->id, 'title' => 'Nova conversa']);
        $answer = app(MidaChatService::class)->send($chat, $agent, 'Como está a casa?', ['shown_message_id' => null, 'voice' => false, 'page' => null]);

        $meta = json_decode((string) DB::table('mida_messages')->where('id', $answer->id)->value('tool_calls'), true);
        $this->assertSame([$process->id], $meta['tool_real_estate_ids'] ?? null, 'the chat writes the index');

        $this->assertSame(0, app(MidaFragmentStore::class)->purgeRealEstateEvidence([$unrelated->id]));
        $this->assertGreaterThanOrEqual(1, app(MidaFragmentStore::class)->purgeRealEstateEvidence([$process->id]));
        $this->assertStringNotContainsString(self::OWNER_7, app(MidaFragmentStore::class)->rendered($answer->id));
        // Nowhere in the conversation (the tool round message included).
        $ids = DB::table('mida_messages')->where('conversation_id', $chat->id)->pluck('id');
        $this->assertSame(0, DB::table('mida_messages')->whereIn('id', $ids)->where('content', 'like', '%'.self::OWNER_7.'%')->count());
        $this->assertSame(0, DB::table('mida_message_fragments')->whereIn('message_id', $ids)->where('content', 'like', '%'.self::OWNER_7.'%')->count());
    }

    private function receipt(User $user, array $realEstateIds): string
    {
        return (string) app(MidaToolEvidence::class)->capture('get_house', ['house_id' => 1], [
            'ok' => true, 'content' => json_encode(['id' => 1, 'title' => 'Moradia'], JSON_THROW_ON_ERROR),
            'real_estate_process_ids' => $realEstateIds,
        ], $user);
    }

    /** Message metadata as the chat service writes it (the index next to tool_lead_ids; the model casts it). */
    private function meta(array $receipts, array $sources = []): array
    {
        $evidence = app(MidaToolEvidence::class);
        $meta = ['tool_evidence' => $receipts, 'tool_lead_ids' => [], 'tool_real_estate_ids' => $evidence->realEstateIds($receipts)];
        foreach ($sources as $position => $sourceReceipts) {
            $meta['fragment_sources'][$position] = ['tool_evidence' => $sourceReceipts, 'process_versions' => []];
        }

        return $meta;
    }

    private function preview(array $realEstateIds): array
    {
        return ['ok' => true, 'content' => json_encode(['dry_run' => true, 'tool' => 'add_process_note',
            'preview' => ['note' => 'SYNTHETIC']], JSON_THROW_ON_ERROR), 'real_estate_process_ids' => $realEstateIds];
    }
}
