<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/** Regression coverage for the round-three bounded synthesis contract. */
class MidaRoundThreeChatTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_multi_process_generation_keeps_one_principal_response_and_source_rows(): void
    {
        $user = $this->staff('CEO', 'round-three@synthetic.test');
        $a = $this->creditProcess($user, 'LF-R3-A', 'Synthetic A')[0];
        $b = $this->creditProcess($user, 'LF-R3-B', 'Synthetic B')[0];
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)
            ->willCallTool('get_process', ['id' => $a->id], 'a')
            ->willCallTool('get_process', ['id' => $b->id], 'b')
            ->willAnswer('PRINCIPAL_SYNTHESIS_A_B');
        $this->app->instance(MidaProvider::class, $provider);

        $answer = app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Compara os meus processos.');

        $this->assertSame(3, $provider->turns(), 'Tool discovery plus one bounded synthesis request per scripted turn.');
        $this->assertSame('fragments', $answer->getRawOriginal('content_format'));
        $this->assertStringContainsString('PRINCIPAL_SYNTHESIS_A_B', (string) $answer->content);
        $this->assertSame(3, DB::table('mida_message_fragments')->where('message_id', $answer->id)->count());
        $meta = (array) $answer->tool_calls;
        $sources = array_values((array) ($meta['fragment_sources'] ?? []));
        $this->assertNotEmpty($sources);
        $this->assertContains($a->id, array_map('intval', array_keys((array) ($sources[0]['process_versions'] ?? []))));
        $this->assertContains($b->id, array_map('intval', array_keys((array) ($sources[0]['process_versions'] ?? []))));
    }

    public function test_generic_follow_up_does_not_reuse_all_historic_processes(): void
    {
        $user = $this->staff('CEO', 'round-three-followup@synthetic.test');
        $a = $this->creditProcess($user, 'LF-R3-FOLLOWUP', 'Synthetic Followup')[0];
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)
            ->willCallTool('get_process', ['id' => $a->id])
            ->willAnswer('PROCESS_ANSWER')
            ->willAnswer('GENERAL_FOLLOWUP');
        $this->app->instance(MidaProvider::class, $provider);

        app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Consulta este processo.');
        $answer = app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Como funciona uma lead?');

        $this->assertSame('GENERAL_FOLLOWUP', $answer->content);
        $this->assertStringNotContainsString('LF-R3-FOLLOWUP', json_encode($provider->request(2), JSON_THROW_ON_ERROR));
    }

    public function test_repeated_process_lookup_does_not_duplicate_source_fragments(): void
    {
        $user = $this->staff('CEO', 'round-three-repeated@synthetic.test');
        [$a] = $this->creditProcess($user, 'LF-R3-REPEATED-A', 'Synthetic Repeated A');
        [$b] = $this->creditProcess($user, 'LF-R3-REPEATED-B', 'Synthetic Repeated B');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)
            ->willCallTool('get_process', ['id' => $a->id], 'a')
            ->willCallTool('get_process', ['id' => $b->id], 'b')
            ->willCallTool('get_process', ['id' => $a->id], 'repeat-a')
            ->willAnswer('REPEATED_SYNTHESIS');
        $this->app->instance(MidaProvider::class, $provider);

        $answer = app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Compara estes processos.');
        $this->assertSame(4, $provider->turns());
        $this->assertSame(3, DB::table('mida_message_fragments')->where('message_id', $answer->id)->count());
        app(\App\Services\Mida\MidaFragmentStore::class)->purge($a->id);
        $this->assertStringNotContainsString('REPEATED_SYNTHESIS', $answer->fresh()->content);
        $this->assertStringContainsString('LF-R3-REPEATED-B', $answer->fresh()->content);
    }

    #[DataProvider('processSizes')]
    public function test_process_list_has_one_model_call_and_server_owned_rows(int $size): void
    {
        $user = $this->staff('CEO', 'round-three-list-'.$size.'@synthetic.test');
        for ($i = 1; $i <= $size; $i++) {
            $this->creditProcess($user, 'LF-R3-LIST-'.$size.'-'.$i, 'Synthetic '.$i);
        }
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)
            ->willCallTool('list_processes', ['limit' => 50])
            ->willAnswer('LIST_DONE');
        $this->app->instance(MidaProvider::class, $provider);

        $answer = app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Quantos processos tenho?');

        $this->assertSame(1, $provider->turns());
        $this->assertSame(min(50, $size) + 1, DB::table('mida_message_fragments')->where('message_id', $answer->id)->count());
    }

    public static function processSizes(): array
    {
        return [[1], [10], [20]];
    }

    #[DataProvider('processSizes')]
    public function test_get_process_batch_has_one_synthesis_request_after_tool_batch(int $size): void
    {
        $user = $this->staff('CEO', 'round-three-get-'.$size.'@synthetic.test');
        $ids = [];
        for ($i = 1; $i <= $size; $i++) {
            $ids[] = $this->creditProcess($user, 'LF-R3-GET-'.$size.'-'.$i, 'Synthetic '.$i)[0]->id;
        }
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class($ids) implements MidaProvider
        {
            public int $calls = 0;

            public function __construct(private array $ids) {}

            public function name(): string
            {
                return 'batch-fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return ['content' => '', 'tool_calls' => array_map(fn ($id, $i) => ['id' => 'p'.$i, 'name' => 'get_process', 'arguments' => json_encode(['id' => $id])], $this->ids, array_keys($this->ids)), 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }

                return ['content' => 'BATCH_SYNTHESIS', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        $before = $this->queries();
        $answer = app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Resume estes processos.');
        $queries = $this->queries() - $before;
        $this->assertSame(2, $provider->calls);
        $this->assertStringContainsString('BATCH_SYNTHESIS', (string) $answer->content);
        $this->assertSame($size > 1 ? $size + 1 : 1, DB::table('mida_message_fragments')->where('message_id', $answer->id)->count());
        $store->purge($ids[0]);
        $this->assertStringNotContainsString('BATCH_SYNTHESIS', $answer->fresh()->content);
        if ($size > 1) {
            $this->assertStringContainsString('LF-R3-GET-'.$size.'-2', $answer->fresh()->content);
        }
        fwrite(STDOUT, json_encode(['get_process_batch' => $size, 'provider_calls' => $provider->calls, 'fragments' => $size > 1 ? $size + 1 : 1, 'sql_queries' => $queries]).PHP_EOL);
    }

    private function queries(): int
    {
        if (! config('database.connections.mida_lifecycle_gate')) {
            config(['database.connections.mida_lifecycle_gate' => config('database.connections.mysql')]);
        }

        return (int) DB::selectOne("SHOW SESSION STATUS LIKE 'Questions'")->Value
            + (int) DB::connection('mida_lifecycle_gate')->selectOne("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    }

    public static function streamInvalidations(): array
    {
        return [['withdraw_before'], ['withdraw_during'], ['delete_before'], ['delete_during'], ['role'], ['cancel'], ['provider_error']];
    }

    #[DataProvider('streamInvalidations')]
    public function test_private_stream_stops_at_source_invalidation_without_late_persistence(string $action): void
    {
        $user = $this->staff('CEO', 'stream-invalidation@synthetic.test');
        $owner = $this->staff('CEO', 'stream-process-owner@synthetic.test');
        [$process, , $consent] = $this->creditProcess($owner, 'LF-PRIVATE-STREAM', 'Synthetic Stream Holder');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $invalidate = function () use ($action, $consent, $user, $process): void {
            if (str_starts_with($action, 'withdraw')) {
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, \Illuminate\Http\Request::create('/synthetic'));
            } elseif (str_starts_with($action, 'delete')) {
                \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
                try {
                    $this->actingAs($user)->delete(route('process.delete', $process->id))->assertSuccessful();
                } finally {
                    \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
                }
            } elseif ($action === 'role') {
                \Spatie\Permission\Models\Role::findOrCreate('Consultant', 'web');
                $user->syncRoles(['Consultant']);
            } elseif ($action === 'provider_error') {
                throw new \RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
            }
        };
        $provider = new class($process->id, $action, $invalidate) implements \App\Services\Mida\Contracts\MidaStreamingProvider
        {
            private int $calls = 0;

            public bool $generating = false;

            public function __construct(private int $id, private string $action, private \Closure $invalidate) {}

            public function name(): string
            {
                return 'private-stream-fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                throw new \LogicException('Expected streaming.');
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [['id' => 'p', 'name' => 'get_process', 'arguments' => json_encode(['id' => $this->id])]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }
                $this->generating = true;
                if (str_ends_with($this->action, '_before')) {
                    ($this->invalidate)();
                }
                $onDelta('PRIVATE_FIRST');
                if (! str_ends_with($this->action, '_before')) {
                    ($this->invalidate)();
                }
                $onDelta('PRIVATE_LATE');

                return ['content' => 'PRIVATE_FIRSTPRIVATE_LATE', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $deltas = [];
        try {
            app(\App\Services\Mida\MidaChatService::class)->stream($chat, $user, 'Consulta o processo.', function ($event, $data) use ($action, $provider, &$deltas): void {
                if ($event === 'delta') {
                    $this->assertTrue($provider->generating);
                    $deltas[] = $data['text'];
                    if ($action === 'cancel') {
                        throw new \RuntimeException('Synthetic client disconnected');
                    }
                }
            });
            $this->fail('Invalidation must abort the provider stream.');
        } catch (\App\Services\Mida\MidaProviderException $e) {
            $this->assertStringNotContainsString('PRIVATE_', $e->getMessage());
        }
        $this->assertSame(str_ends_with($action, '_before') ? [] : ['PRIVATE_FIRST'], $deltas);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_FIRSTPRIVATE_LATE']);
        $this->assertSame(0, $chat->messages()->count());
    }

    public function test_zero_deadline_fails_before_provider_and_does_not_persist_private_content(): void
    {
        $user = $this->staff('CEO', 'round-three-deadline@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public function name(): string
            {
                return 'deadline-fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                return ['content' => 'PRIVATE_LATE', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        config(['services.mida.timeout_seconds' => 0]);

        try {
            app(\App\Services\Mida\MidaChatService::class)->send($chat, $user, 'Olá');
            $this->fail('Expected deadline failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.', $e->getMessage());
            $this->assertSame(0, $provider->calls);
            $this->assertDatabaseMissing('mida_messages', ['content' => 'PRIVATE_LATE']);
        }
    }

    public function test_streaming_provider_deltas_are_incremental_for_a_private_turn(): void
    {
        $user = $this->staff('CEO', 'round-three-stream@synthetic.test');
        $process = $this->creditProcess($user, 'LF-R3-STREAM', 'Synthetic Stream')[0];
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class($process->id) implements \App\Services\Mida\Contracts\MidaStreamingProvider
        {
            public bool $generating = false;

            private int $calls = 0;

            public function __construct(private int $processId) {}

            public function name(): string
            {
                return 'stream-fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => 'PRIVATE_ONE_PRIVATE_TWO', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [['id' => 'p', 'name' => 'get_process', 'arguments' => json_encode(['id' => $this->processId])]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }
                $this->generating = true;
                $onDelta('PRIVATE_ONE');
                $onDelta('PRIVATE_TWO');
                $this->generating = false;

                return $this->chat($messages, $tools);
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $deltas = [];
        app(\App\Services\Mida\MidaChatService::class)->stream($chat, $user, 'Olá', function ($event, $data) use (&$deltas, $provider): void {
            if ($event === 'delta') {
                $this->assertTrue($provider->generating);
                $deltas[] = $data['text'];
            }
        });
        $this->assertSame(['PRIVATE_ONE', 'PRIVATE_TWO'], $deltas);
    }
}
