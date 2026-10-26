<?php

namespace Tests\Feature\Mida;

use App\Models\AccountHolder;
use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use App\Services\SecondHolderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaSecondHolderRemovalTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private function scenario(): array
    {
        $this->setUpProcessEmail();
        $user = $this->staff('CEO', 'holder-removal@synthetic.test');
        [$proposal, $first] = $this->creditProcess($user, 'LF-HOLDER-REMOVE', 'Synthetic First');
        [$independent] = $this->creditProcess($user, 'LF-HOLDER-INDEPENDENT', 'Synthetic Independent');
        $holder = new AccountHolder;
        $holder->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id,
            'name' => 'Synthetic Second',
            'email' => 'second-holder@synthetic.test',
            'phone_number' => '000 000 000',
            'first_holder' => false,
            'added_at' => now(),
            'added_by_user_id' => $user->id,
        ])->save();

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Consulta de processos']);
        $message = $conversation->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $oldSnapshot = $store->snapshot([$proposal->id], $user);
        $store->write($message, [
            ['proposal_id' => $proposal->id, 'content' => 'PRIVATE_SECOND_HOLDER'],
            ['proposal_id' => $independent->id, 'content' => 'PRIVATE_INDEPENDENT'],
            ['content' => 'GENERAL'],
        ], $user, $store->snapshot([$proposal->id, $independent->id], $user));

        return [$user, $proposal, $holder, $conversation, $message, $store, $oldSnapshot];
    }

    public function test_removing_added_holder_purges_only_its_process_fragment(): void
    {
        [$user, $proposal, $holder, $conversation, $message, $store, $oldSnapshot] = $this->scenario();

        SecondHolderService::remove($proposal, $holder, $user);

        $this->assertDatabaseMissing('account_holders', ['id' => $holder->id]);
        $this->assertSame("PRIVATE_INDEPENDENT\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_SECOND_HOLDER']);

        $freshSnapshot = $store->snapshot([$proposal->id], $user);
        $this->assertGreaterThan($oldSnapshot[$proposal->id], $freshSnapshot[$proposal->id]);

        $freshMessage = $conversation->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $this->assertSame(0, $store->write($freshMessage, [
            ['proposal_id' => $proposal->id, 'content' => 'OLD_TOKEN_MUST_FAIL'],
        ], $user, $oldSnapshot));
        $this->assertSame(1, $store->write($freshMessage, [
            ['proposal_id' => $proposal->id, 'content' => 'FRESH_A_ALLOWED'],
        ], $user, $freshSnapshot));
        $this->assertSame('FRESH_A_ALLOWED', $freshMessage->fresh()->content);
    }

    public function test_outer_rollback_preserves_holder_and_never_purged_derivatives(): void
    {
        [$user, $proposal, $holder, $conversation, $message, $store, $oldSnapshot] = $this->scenario();
        DB::beginTransaction();
        SecondHolderService::remove($proposal, $holder, $user);
        $this->assertSame("PRIVATE_INDEPENDENT\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseHas('mida_message_fragments', ['content' => 'PRIVATE_SECOND_HOLDER', 'state' => 'active']);
        DB::rollBack();
        $this->assertDatabaseHas('account_holders', ['id' => $holder->id]);
        $this->assertSame("PRIVATE_SECOND_HOLDER\n\nPRIVATE_INDEPENDENT\n\nGENERAL", $message->fresh()->content);
        $this->assertFalse($store->current($proposal->id, $oldSnapshot[$proposal->id], $user));
    }

    public function test_removed_holder_memory_is_purged_without_touching_independent_memories(): void
    {
        [$user, $proposal, $holder, $conversation, $message, $store] = $this->scenario();
        $private = MidaMemory::create(['user_id' => $user->id, 'key' => 'private_note', 'value' => 'Synthetic Second prefere manhãs.', 'source' => 'stated']);
        $first = MidaMemory::create(['user_id' => $user->id, 'key' => 'first_note', 'value' => 'Synthetic First prefere tardes.', 'source' => 'stated']);
        $general = app(MidaMemoryService::class)->remember($user, 'style', 'Respostas curtas.')['memory'];
        // Model a source trusted before this hardening, rather than granting
        // trust to historical client data merely because it was recalled.
        DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->insert([
            'memory_id' => $private->id, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $versions = $store->memorySnapshot([$private->only(['id', 'key', 'value'])], $user);
        $this->assertSame([$private->id => 1], $versions);
        $dependent = $store->legacyTurn($conversation, $user, 'PRIVATE_QUESTION', 'PRIVATE_MEMORY_ANSWER', 1, $versions);
        $this->assertSame('PRIVATE_MEMORY_ANSWER', $dependent->content);
        $independent = $conversation->messages()->create(['role' => 'user', 'content' => 'HISTORICAL_INDEPENDENT']);
        $knownIndependent = $conversation->messages()->create([
            'role' => 'assistant', 'content' => 'KNOWN_INDEPENDENT',
            'tool_calls' => ['memory_ids' => [], 'memory_versions' => []],
        ]);
        SecondHolderService::remove($proposal, $holder, $user);
        $this->assertDatabaseMissing('mida_memories', ['id' => $private->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $first->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $general->id]);
        $this->assertSame('Removido', $dependent->fresh()->getRawOriginal('content'));
        $this->assertSame('Removido', $independent->fresh()->content);
        $this->assertDatabaseHas('mida_messages', ['id' => $independent->id, 'content' => 'HISTORICAL_INDEPENDENT']);
        $this->assertSame('KNOWN_INDEPENDENT', $knownIndependent->fresh()->content);
        $this->assertSame('Consulta de processos', $conversation->fresh()->title);
        $late = $store->legacyTurn($conversation, $user, 'STALE_QUESTION', 'STALE_MEMORY_ANSWER', 1, $versions);
        $this->assertSame('Removido', $late->content);
        $this->assertDatabaseMissing('mida_messages', ['content' => 'STALE_MEMORY_ANSWER']);
    }

    public function test_removal_cannot_reopen_a_withdrawn_process(): void
    {
        [$user, $proposal, $holder, $conversation, $message, $store] = $this->scenario();
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();
        $store->purge($proposal->id);
        SecondHolderService::remove($proposal, $holder, $user);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertSame([], $store->snapshot([$proposal->id], $user));
        $this->assertSame("PRIVATE_INDEPENDENT\n\nGENERAL", $message->fresh()->content);
    }

    public static function firstDocumentLookups(): array
    {
        return [[false, false], [true, false], [false, true], [true, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('firstDocumentLookups')]
    public function test_first_document_lookup_cannot_adopt_a_version_restored_after_holder_removal(bool $byNumber, bool $stream): void
    {
        [$user, $proposal, $holder, , , $store] = $this->scenario();
        \Illuminate\Support\Facades\Storage::fake('private');
        $holder->forceFill(['identity_document_type' => 'CC'])->save();
        \App\Models\FundingRequiredDocument::create([
            'financing_type' => 'Crédito Pessoal', 'title' => 'Identificação',
            'is_required' => true, 'is_per_holder' => true, 'order' => 1,
        ]);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $tools = app(\App\Services\Mida\MidaToolRegistry::class);
        $proxy = \Mockery::mock($tools)->makePartial();
        $proxy->shouldReceive('executeForChat')->once()->with('get_process_documents_status', \Mockery::any(), \Mockery::on(fn ($actor) => $actor instanceof \App\Models\User && $actor->is($user)))
            ->andReturnUsing(function ($name, $args, $actor) use ($tools, $proposal, $holder): array {
                $result = $tools->executeForChat($name, $args, $actor);
                $this->assertTrue($result['ok']);
                $this->assertStringContainsString('Synthetic Second', $result['content']);
                SecondHolderService::remove($proposal, $holder, $actor);

                return $result;
            });
        $this->app->instance(\App\Services\Mida\MidaToolRegistry::class, $proxy);
        $provider = (new \Tests\Fixtures\MidaFakeProvider)
            ->willCallTool('get_process_documents_status', $byNumber ? ['process_number' => $proposal->number] : ['process_id' => $proposal->id])
            ->willAnswer('STALE_DOCUMENT_ANSWER');
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $provider);

        $rejected = false;
        $deltas = [];
        try {
            $service = app(\App\Services\Mida\MidaChatService::class);
            if ($stream) {
                $service->stream($chat, $user, 'Consulta os documentos.', function ($event, $data) use (&$deltas): void {
                    if ($event === 'delta') {
                        $deltas[] = $data['text'];
                    }
                });
            } else {
                $service->send($chat, $user, 'Consulta os documentos.');
            }
        } catch (\RuntimeException $e) {
            $rejected = true;
            $this->assertStringNotContainsString('Synthetic Second', $e->getMessage());
        }
        $this->assertTrue($rejected, 'The old document payload must be rejected before another provider request.');
        $this->assertSame(1, $provider->turns());
        $this->assertSame([], $deltas);
        $this->assertDatabaseMissing('mida_messages', ['content' => 'STALE_DOCUMENT_ANSWER']);
        $this->assertNotEmpty($store->snapshot([$proposal->id], $user), 'New reads of the remaining holder stay authorized.');
    }
}
