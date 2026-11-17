<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaMemoryHistoryRegressionTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
    }

    public static function operations(): array
    {
        return [['remember'], ['forget'], ['evict']];
    }

    #[DataProvider('operations')]
    public function test_memory_mutation_preserves_all_22_independent_messages_and_title(string $operation): void
    {
        $user = $this->staff('CEO', 'history@synthetic.test');
        $memoryService = app(MidaMemoryService::class);
        $memory = $memoryService->remember($user, 'response_style', 'Prefiro respostas curtas.')['memory'];
        $memory->update(['last_used_at' => now()->subDay()]);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Independent legitimate title']);
        for ($i = 0; $i < 22; $i++) {
            $chat->messages()->create(['role' => $i % 2 === 0 ? 'user' : 'assistant', 'content' => 'INDEPENDENT_'.$i,
                'tool_calls' => ['memory_ids' => [], 'memory_versions' => []]]);
        }
        $before = DB::table('mida_messages')->where('conversation_id', $chat->id)->orderBy('id')->pluck('content', 'id')->all();
        $store = app(MidaFragmentStore::class);
        $versions = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
        $dependentChat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Derived style title']);
        $dependent = $store->legacyTurn($dependentChat, $user, 'Recall my style', 'DEPENDENT_STYLE', 1, $versions);
        if ($operation === 'remember') {
            $memoryService->remember($user, 'response_style', 'Prefiro respostas detalhadas.');
        } elseif ($operation === 'forget') {
            $memoryService->forget($user, 'response_style');
        } else {
            for ($i = 1; $i < MidaMemoryService::MAX_ENTRIES; $i++) {
                MidaMemory::create(['user_id' => $user->id, 'key' => 'style_'.$i, 'value' => 'Prefiro texto organizado.', 'source' => 'stated', 'last_used_at' => now()]);
            }
            $memoryService->remember($user, 'new_style', 'Prefiro tabelas concisas.');
            $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        }
        $this->assertSame($before, DB::table('mida_messages')->where('conversation_id', $chat->id)->orderBy('id')->pluck('content', 'id')->all());
        $this->assertSame('Independent legitimate title', $chat->fresh()->title);
        $this->assertSame('Removido', $dependent->fresh()->getRawOriginal('content'));
        $this->assertSame('Removido', $dependentChat->fresh()->title);
        $this->expectException(\RuntimeException::class);
        $store->memoryTool($versions, $user, fn () => $this->fail('Old memory snapshot was resurrected.'));
    }
}
