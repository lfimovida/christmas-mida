<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\ProcessNote;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaTurnContextRegressionTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const V1 = 'Prefiro respostas curtas.';

    private const V2 = 'Prefiro respostas detalhadas.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['services.mida.enabled' => true, 'process_email.enabled' => false]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => '["CEO"]', 'type' => 'json']);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    private function provider(\Closure $script): object
    {
        $provider = new class($script) implements MidaStreamingProvider
        {
            public array $requests = [];

            public function __construct(private \Closure $script) {}

            public function name(): string
            {
                return 'turn-context-fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $index = count($this->requests);
                $this->requests[] = $messages;

                return ($this->script)($index, $messages, $tools);
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $response = $this->chat($messages, $tools);
                foreach (mb_str_split((string) $response['content'], 5) as $delta) {
                    $onDelta($delta);
                }

                return $response;
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    public function test_mismatched_conversation_owner_is_rejected_before_provider_or_writes(): void
    {
        $owner = $this->staff('CEO', 'owner@synthetic.test');
        $other = $this->staff('CEO', 'other@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $chat->messages()->create(['role' => 'user', 'content' => 'PRIVATE_OWNER_HISTORY']);
        $provider = $this->provider(fn () => self::answer('UNEXPECTED'));
        foreach ([false, true] as $stream) {
            try {
                $service = $this->app->make(MidaChatService::class);
                $stream ? $service->stream($chat, $other, 'Olá', fn () => $this->fail('Unexpected emission'))
                    : $service->send($chat, $other, 'Olá');
                $this->fail('Expected owner check.');
            } catch (\RuntimeException $e) {
                $this->assertSame('A conversa já não está disponível.', $e->getMessage());
            }
        }
        $this->assertSame([], $provider->requests);
        $this->assertSame(1, $chat->messages()->count());
    }

    public function test_private_conversation_title_is_not_recorded_in_query_logs(): void
    {
        $owner = $this->staff('CEO', 'title-owner@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        DB::enableQueryLog();
        try {
            $this->actingAs($owner)->putJson('/web-api/mida/conversations/'.$chat->id.'/title', ['title' => 'PRIVATE_TITLE_F01'])
                ->assertOk()->assertJsonPath('conversation.title', 'PRIVATE_TITLE_F01');
            $this->assertStringNotContainsString('PRIVATE_TITLE_F01', json_encode(DB::getQueryLog()));
            $this->assertTrue(DB::logging());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private static function answer(string $content): array
    {
        return ['content' => $content, 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
    }

    private static function tool(string $name, array $arguments, string $content = ''): array
    {
        return ['content' => $content, 'tool_calls' => [['id' => 'call', 'name' => $name, 'arguments' => json_encode($arguments)]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
    }

    private function turn($conversation, $user, string $text, bool $stream, array &$deltas)
    {
        $deltas = [];

        return $stream
            ? app(MidaChatService::class)->stream($conversation, $user, $text, static function ($event, $data) use (&$deltas) {
                if ($event === 'delta') {
                    $deltas[] = $data['text'];
                }
            })
            : app(MidaChatService::class)->send($conversation, $user, $text);
    }

    public static function followUps(): array
    {
        return [
            'english send' => ['responde em inglês', false, 'Process A: synthetic note explained.'],
            'english stream' => ['responde em inglês', true, 'Process A: synthetic note explained.'],
            'note send' => ['explica apenas esta nota', false, 'Nota sintética de A explicada.'],
            'note stream' => ['explica apenas esta nota', true, 'Nota sintética de A explicada.'],
        ];
    }

    #[DataProvider('followUps')]
    public function test_process_follow_up_keeps_instruction_separate_from_valid_sources(string $instruction, bool $stream, string $expected): void
    {
        $user = $this->staff('CEO', 'turn-context@synthetic.test');
        [$process] = $this->creditProcess($user, 'LF-TURN-CONTEXT-A', 'Synthetic Alpha');
        ProcessNote::create(['proposal_id' => $process->id, 'user_id' => $user->id, 'note' => 'Nota sintética de A.']);
        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = $this->provider(function ($index, $messages, $tools) use ($process, $instruction, $expected) {
            if ($index === 0) {
                return self::tool('get_process', ['id' => $process->id]);
            }
            if ($tools !== []) {
                return self::answer('SHARED_FINAL_NOT_A_SOURCE');
            }
            $context = json_decode($messages[1]['content'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['history', 'sources'], array_keys($context));
            $this->assertStringContainsString('LF-TURN-CONTEXT-A', json_encode($context));
            $this->assertStringNotContainsString('SHARED_FINAL_NOT_A_SOURCE', json_encode($context));
            $this->assertStringNotContainsString('LF-TURN-CONTEXT-B', json_encode($context));
            $this->assertSame('user', $messages[2]['role']);
            if ($index === 2) {
                return self::answer('LF-TURN-CONTEXT-A: Nota sintética de A.');
            }
            $this->assertSame($instruction, $messages[2]['content']);
            $this->assertNotEmpty($context['history']);
            $this->assertSame([], $context['sources']);

            return self::answer($expected);
        });
        $deltas = [];
        $this->turn($conversation, $user, 'consulta o processo A', $stream, $deltas);
        $answer = $this->turn($conversation, $user, $instruction, $stream, $deltas);
        $this->assertSame($expected, $answer->content);
        $this->assertCount(5, $provider->requests);
        $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $answer->id, 'proposal_id' => $process->id]);
        if ($stream) {
            $this->assertSame($expected, implode('', $deltas));
        }
    }

    public static function memoryOperations(): array
    {
        return ['update send' => ['remember', false], 'update stream' => ['remember', true], 'forget send' => ['forget', false], 'forget stream' => ['forget', true]];
    }

    #[DataProvider('memoryOperations')]
    public function test_memory_mutation_preserves_own_turn_and_rebuilds_context(string $operation, bool $stream): void
    {
        $user = $this->staff('CEO', 'memory-turn@synthetic.test');
        $memory = app(MidaMemoryService::class)->remember($user, 'response_style', self::V1)['memory'];
        $store = app(MidaFragmentStore::class);
        $oldVersions = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $request = $operation === 'remember' ? 'Atualiza o estilo para respostas detalhadas.' : 'Esquece a preferência de estilo.';
        $confirmation = $operation === 'remember' ? 'Preferência atualizada.' : 'Preferência esquecida.';
        $provider = $this->provider(function ($index, $messages) use ($operation, $confirmation) {
            $serialized = json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($index === 0) {
                $this->assertStringContainsString(self::V1, $messages[0]['content']);

                return self::answer(self::V1);
            }
            if ($index === 1) {
                $this->assertStringContainsString(self::V1, $messages[0]['content']);
                $args = ['key' => 'response_style'];
                if ($operation === 'remember') {
                    $args['value'] = self::V2;
                }
                $result = self::tool($operation, $args, self::V1);
                $result['tool_calls'][] = ['id' => 'stale', 'name' => 'remember', 'arguments' => json_encode(['key' => 'resurrection', 'value' => self::V1])];

                return $result;
            }
            $this->assertStringNotContainsString(self::V1, $serialized);
            if ($operation === 'remember') {
                $this->assertStringContainsString(self::V2, $messages[0]['content']);
            } else {
                $this->assertStringNotContainsString('O QUE SABES SOBRE ESTE UTILIZADOR', $messages[0]['content']);
            }

            return self::answer($index === 2 ? $confirmation : 'Turno seguinte sem memória antiga.');
        });
        $deltas = [];
        $recalled = $this->turn($conversation, $user, 'Recorda a minha preferência.', $stream, $deltas);
        $this->assertSame(self::V1, $recalled->content);
        $answer = $this->turn($conversation, $user, $request, $stream, $deltas);
        $this->assertSame($request, $conversation->messages()->where('role', 'user')->orderByDesc('id')->first()->content);
        $this->assertSame($confirmation, $answer->content);
        $this->assertSame('Removido', $recalled->fresh()->content);
        $this->assertDatabaseMissing('mida_memories', ['user_id' => $user->id, 'key' => 'resurrection']);
        if ($stream) {
            $this->assertSame($confirmation, implode('', $deltas));
        }
        $this->turn($conversation, $user, 'Qual é o estilo atual?', $stream, $deltas);
        $this->assertCount(4, $provider->requests);
        $lifecycle = DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->first();
        $this->assertSame(2, (int) $lifecycle->version);
        if ($operation === 'remember') {
            $this->assertFalse((bool) $lifecycle->revoked);
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id, 'value' => self::V2]);
            $this->assertSame(2, (int) $answer->tool_calls['memory_versions'][$memory->id]);
        } else {
            $this->assertTrue((bool) $lifecycle->revoked);
            $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
            $this->assertSame([], $answer->tool_calls['memory_versions']);
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O contexto da Mida deixou de estar disponível.');
        $store->memoryTool($oldVersions, $user, static fn () => throw new \LogicException('Stale writer executed.'));
    }

    public function test_update_confirmation_is_still_redacted_if_new_memory_is_revoked_during_generation(): void
    {
        $user = $this->staff('CEO', 'memory-race@synthetic.test');
        app(MidaMemoryService::class)->remember($user, 'response_style', self::V1);
        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider(function ($index) use ($user) {
            if ($index === 0) {
                return self::tool('remember', ['key' => 'response_style', 'value' => self::V2]);
            }
            app(MidaMemoryService::class)->forget($user, 'response_style');

            return self::answer(self::V2);
        });
        $deltas = [];
        $answer = $this->turn($conversation, $user, 'Atualiza a preferência.', true, $deltas);
        $this->assertSame('Removido', $answer->content);
        $this->assertSame(['Removido'], $deltas);
        $this->assertDatabaseMissing('mida_messages', ['content' => self::V2]);
    }
}
