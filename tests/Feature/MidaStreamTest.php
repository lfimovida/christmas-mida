<?php

namespace Tests\Feature;

use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use App\Services\Mida\MidaProviderException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The SSE contract of POST /web-api/mida/conversations/{id}/messages/stream.
 *
 * The frontend is written against these exact event names and payload shapes, so
 * this test is the contract: change an event name here and the widget goes
 * silent in production without a single PHP error. It also pins the thing the
 * streaming path is easiest to get wrong — that the message it persists is
 * IDENTICAL to the one the old, non-streaming endpoint would have written.
 *
 * NOTE: needs MySQL (the migrations are MySQL-only — information_schema lookups
 * and USING HASH indexes), so it does not run on a SQLite box.
 */
class MidaStreamTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private MidaConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');

        config()->set('services.mida.enabled', true);
        config()->set('services.mida.max_tool_iterations', 6);
        config()->set('services.mida.timeout_seconds', 90);

        $this->user = User::factory()->create();
        $this->user->assignRole('Consultant');

        // The controller is behind the visibility gate, whose default audience never
        // includes a Consultant (CEO + SuperAdmin + MarketingDirector).
        // Without this row every request here 404s before the stream is ever opened.
        \App\Models\GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode(['Consultant']),
            'type' => 'json',
        ]);

        $this->conversation = MidaConversation::create([
            'user_id' => $this->user->id,
            'title' => 'Nova conversa',
        ]);
    }

    /**
     * A scripted provider: each call pops the next canned turn and, for the text
     * of that turn, hands it back one fragment at a time exactly as Azure would.
     *
     * @param array<int, array> $turns
     */
    private function fakeProvider(array $turns, ?\stdClass $spy = null): MidaStreamingProvider
    {
        return new class($turns, $spy) implements MidaStreamingProvider
        {
            public function __construct(private array $turns, private ?\stdClass $spy)
            {
            }

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                if ($this->spy) {
                    $this->spy->messages[] = $messages;
                }

                return array_shift($this->turns) ?? $this->stop('');
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                if ($this->spy) {
                    $this->spy->messages[] = $messages;
                }

                $turn = array_shift($this->turns) ?? $this->stop('');

                // Fragment the text the way the wire does: this is what makes the
                // test able to tell "streamed" from "sent in one blob".
                foreach (mb_str_split((string) ($turn['content'] ?? ''), 5) as $piece) {
                    if ($piece !== '') {
                        $onDelta($piece);
                    }
                }

                return $turn;
            }

            private function stop(string $content): array
            {
                return [
                    'content' => $content, 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0,
                ];
            }
        };
    }

    private function turn(string $content, array $toolCalls = [], int $tokens = 0): array
    {
        return [
            'content' => $content,
            'tool_calls' => $toolCalls,
            'finish_reason' => $toolCalls === [] ? 'stop' : 'tool_calls',
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => $tokens,
        ];
    }

    /** @return array<int, array{event: string, data: array}> */
    private function parseSse(string $body): array
    {
        $events = [];
        foreach (preg_split("/\n\n+/", trim($body)) as $frame) {
            if (trim($frame) === '') {
                continue;
            }

            $event = null;
            $data = null;
            foreach (explode("\n", $frame) as $line) {
                if (str_starts_with($line, 'event: ')) {
                    $event = substr($line, 7);
                }
                if (str_starts_with($line, 'data: ')) {
                    $data = json_decode(substr($line, 6), true);
                }
            }

            if ($event !== null) {
                $events[] = ['event' => $event, 'data' => $data];
            }
        }

        return $events;
    }

    private function stream(string $message = 'quem sou eu?'): array
    {
        $response = $this->actingAs($this->user)
            ->post("/web-api/mida/conversations/{$this->conversation->id}/messages/stream", ['message' => $message]);

        $response->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));
        $response->assertHeader('X-Accel-Buffering', 'no');
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));

        return $this->parseSse($response->streamedContent());
    }

    public function test_a_tool_turn_streams_tool_then_delta_then_done_in_that_order(): void
    {
        $this->app->instance(MidaStreamingProvider::class, $provider = $this->fakeProvider([
            // 1st turn: the model asks for a tool.
            $this->turn('', [['id' => 'c1', 'name' => 'get_current_user', 'arguments' => '{}']], 40),
            // 2nd turn: the answer, streamed.
            $this->turn('És Consultant.', [], 60),
        ]));
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $provider);

        $events = $this->stream();

        $names = array_column($events, 'event');
        $this->assertSame('tool', $names[0], 'O evento tool tem de chegar antes de qualquer texto.');
        $this->assertSame('done', end($names), 'A stream termina sempre em done.');
        $this->assertContains('delta', $names);
        $this->assertNotContains('error', $names);

        // Exactly one terminator.
        $this->assertSame(1, count(array_filter($names, fn ($n) => $n === 'done' || $n === 'error')));

        // The tool event carries what the UI shows.
        $this->assertSame('get_current_user', $events[0]['data']['name']);
        $this->assertSame('A confirmar quem és…', $events[0]['data']['label']);

        // The deltas reassemble into the final text — and there is more than one
        // of them, which is the whole point of the endpoint.
        $deltas = array_values(array_filter($events, fn ($e) => $e['event'] === 'delta'));
        $this->assertGreaterThan(1, count($deltas));
        $this->assertSame('És Consultant.', implode('', array_column(array_column($deltas, 'data'), 'text')));
    }

    public function test_the_done_event_matches_the_persisted_message(): void
    {
        $this->app->instance(MidaStreamingProvider::class, $provider = $this->fakeProvider([
            $this->turn('Tens 3 processos.', [], 123),
        ]));
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $provider);

        $events = $this->stream('quantos processos tenho?');
        $done = end($events);

        $this->assertSame('done', $done['event']);

        $assistant = MidaMessage::where('conversation_id', $this->conversation->id)
            ->where('role', 'assistant')->latest('id')->firstOrFail();

        $this->assertSame($assistant->id, $done['data']['message_id']);
        $this->assertSame($assistant->content, $done['data']['content']);
        $this->assertSame('Tens 3 processos.', $done['data']['content']);
        $this->assertSame(123, $done['data']['tokens']);
        $this->assertSame(123, (int) $assistant->tokens_used);

        // The user turn is persisted exactly as the non-streaming path does.
        $this->assertDatabaseHas('mida_messages', [
            'conversation_id' => $this->conversation->id,
            'role' => 'user',
            'content' => 'quantos processos tenho?',
        ]);

        // And the auto-title fired, same as sendMessage().
        $this->assertSame('quantos processos tenho?', $this->conversation->fresh()->title);
    }

    /**
     * The streaming and non-streaming endpoints must write the same row. They
     * share converse(); this is the test that notices if someone splits them.
     */
    public function test_streaming_persists_what_the_non_streaming_endpoint_would(): void
    {
        $reply = 'A tua carteira está desbloqueada.';

        $this->app->instance(MidaStreamingProvider::class, $p1 = $this->fakeProvider([$this->turn($reply, [], 77)]));
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $p1);
        $this->stream('a carteira?');
        $streamed = MidaMessage::where('role', 'assistant')->latest('id')->firstOrFail();

        $other = MidaConversation::create(['user_id' => $this->user->id, 'title' => 'Nova conversa']);
        $this->app->instance(MidaStreamingProvider::class, $p2 = $this->fakeProvider([$this->turn($reply, [], 77)]));
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $p2);
        $this->actingAs($this->user)
            ->post("/web-api/mida/conversations/{$other->id}/messages", ['message' => 'a carteira?'])
            ->assertOk();
        $plain = MidaMessage::where('conversation_id', $other->id)->where('role', 'assistant')->firstOrFail();

        $this->assertSame($plain->role, $streamed->role);
        $this->assertSame($plain->content, $streamed->content);
        $this->assertSame((int) $plain->tokens_used, (int) $streamed->tokens_used);
    }

    public function test_a_provider_failure_emits_error_and_closes_the_stream(): void
    {
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, new class implements MidaStreamingProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                throw new MidaProviderException('O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.', 429);
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                throw new MidaProviderException('O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.', 429);
            }
        });

        $events = $this->stream();
        $names = array_column($events, 'event');

        $this->assertSame(['error'], $names);
        $this->assertStringContainsString('sobrecarregado', $events[0]['data']['message']);

        // A failed turn must not leave a half-written assistant message behind.
        $this->assertDatabaseMissing('mida_messages', [
            'conversation_id' => $this->conversation->id,
            'role' => 'assistant',
        ]);
    }

    public function test_the_stream_endpoint_is_scoped_to_the_caller(): void
    {
        $intruder = User::factory()->create();
        $intruder->assignRole('Consultant');

        // The guest call goes FIRST: actingAs() sticks for the rest of the test, so once the
        // intruder is signed in there is no way back to an anonymous request here.
        $this->post("/web-api/mida/conversations/{$this->conversation->id}/messages/stream", ['message' => 'olá'])
            ->assertRedirect();

        $this->actingAs($intruder)
            ->post("/web-api/mida/conversations/{$this->conversation->id}/messages/stream", ['message' => 'olá'])
            ->assertForbidden();
    }
}
