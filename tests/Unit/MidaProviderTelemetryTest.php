<?php

namespace Tests\Unit;

use App\Services\Mida\FireworksProvider;
use App\Services\Mida\MidaFallbackProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * Per-call telemetry of the Mida provider («Mida provider call», and the
 * answered/failed lines of MidaFallbackProvider): timings, tokens, 429 waits,
 * the request id and — when a turn is cut — the phase it was in. Never any
 * content: prompts, reasoning, answers and tool arguments carry markers that
 * must not appear in any log context.
 *
 * Only synthetic prompts; no database — the provider only talks HTTP.
 */
class MidaProviderTelemetryTest extends TestCase
{
    private const FW_URL = 'api.fireworks.test/*';

    private const MARKERS = ['PROMPT_MARKER_7731', 'REASONING_MARKER_7731', 'ANSWER_MARKER_7731', 'ARGS_MARKER_7731', 'fw-test-key'];

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mida.fireworks', [
            'api_key' => 'fw-test-key',
            'base_url' => 'https://api.fireworks.test/inference/v1/',
            'model' => 'accounts/fireworks/models/deepseek-v4p1-flash',
            'fallback_model' => '',
            'timeout' => 60,
            'stream_timeout' => 120,
            'connect_timeout' => 10,
        ]);
        config()->set('services.mida.max_tokens', 512);
        config()->set('services.mida.temperature', 0.4);
        Http::preventStrayRequests();

        $this->logged = [];
        Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            Log::shouldReceive($level)->andReturnUsing(function ($message, $context = []) use ($level) {
                $this->logged[] = ['level' => $level, 'message' => $message, 'context' => $context];
            });
        }
    }

    private function sse(array $chunks): string
    {
        $body = '';
        foreach ($chunks as $chunk) {
            $body .= 'data: '.json_encode($chunk, JSON_UNESCAPED_UNICODE)."\n\n";
        }

        return $body."data: [DONE]\n\n";
    }

    private function delta(array $delta, ?string $finish = null): array
    {
        return ['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]];
    }

    private function reasoningAndToolStream(): string
    {
        return $this->sse([
            $this->delta(['role' => 'assistant']),
            $this->delta(['reasoning_content' => 'REASONING_MARKER_7731 a pensar']),
            $this->delta(['content' => 'ANSWER_MARKER_7731']),
            $this->delta(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"ARGS_']]]]),
            $this->delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => 'MARKER_7731"}']]]], 'tool_calls'),
            ['choices' => [], 'usage' => [
                'prompt_tokens' => 24000, 'completion_tokens' => 900, 'total_tokens' => 24900,
                'prompt_tokens_details' => ['cached_tokens' => 23000],
                'completion_tokens_details' => ['reasoning_tokens' => 850],
            ]],
        ]);
    }

    private function headers(): array
    {
        return [
            'Content-Type' => 'text/event-stream',
            'x-request-id' => 'req-abc123',
            'fireworks-server-time-to-first-token' => '0.518',
            'fireworks-prompt-tokens' => '24000',
            'x-ratelimit-over-limit' => 'no',
        ];
    }

    private function messages(): array
    {
        return [['role' => 'user', 'content' => 'PROMPT_MARKER_7731 que tempo faz?']];
    }

    private function tools(): array
    {
        return [['type' => 'function', 'function' => ['name' => 'get_weather', 'description' => 'Synthetic.', 'parameters' => ['type' => 'object', 'properties' => []]]]];
    }

    /** @return list<array> */
    private function contexts(string $message): array
    {
        return array_values(array_map(fn ($l) => $l['context'], array_filter($this->logged, fn ($l) => $l['message'] === $message)));
    }

    private function assertNoContentLogged(): void
    {
        $all = json_encode($this->logged, JSON_UNESCAPED_UNICODE);
        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $all, "A log line carried content ({$marker}).");
        }
    }

    public function test_a_streamed_call_logs_timings_usage_finish_reason_and_request_id_without_content(): void
    {
        Http::fake([self::FW_URL => Http::response($this->reasoningAndToolStream(), 200, $this->headers())]);

        $provider = new MidaFallbackProvider([new FireworksProvider(sleeper: fn () => null)]);
        $result = $provider->chatStream($this->messages(), $this->tools(), fn () => null);
        $this->assertSame('tool_calls', $result['finish_reason']);

        $calls = $this->contexts('Mida provider call');
        $this->assertCount(1, $calls);
        $call = $calls[0];
        $this->assertSame('fireworks', $call['provider']);
        $this->assertSame('ok', $call['outcome']);
        $this->assertSame(1, $call['attempt']);
        $this->assertTrue($call['streaming']);
        $this->assertSame(200, $call['status']);
        foreach (['headers_ms', 'first_frame_ms', 'first_reasoning_ms', 'first_content_ms', 'first_tool_call_ms', 'end_ms', 'max_read_gap_ms'] as $field) {
            $this->assertIsInt($call[$field], $field);
        }
        $this->assertLessThanOrEqual($call['first_content_ms'], $call['first_reasoning_ms']);
        $this->assertLessThanOrEqual($call['first_tool_call_ms'], $call['first_content_ms']);
        $this->assertSame(24000, $call['prompt_tokens']);
        $this->assertSame(900, $call['completion_tokens']);
        $this->assertSame(850, $call['reasoning_tokens']);
        $this->assertSame(23000, $call['cached_tokens']);
        $this->assertSame('tool_calls', $call['finish_reason']);
        $this->assertSame(1, $call['tool_call_count']);
        $this->assertSame(6, $call['frames']);
        $this->assertGreaterThan(0, $call['reasoning_chars']);
        $this->assertSame('req-abc123', $call['request_id']);
        $this->assertSame('x-request-id', $call['request_id_header']);
        $this->assertSame(0.518, $call['server_ttft_s']);
        $this->assertSame(24000, $call['server_prompt_tokens']);
        $this->assertSame('no', $call['over_limit']);
        $this->assertSame(0, $call['rate_limited']);
        $this->assertSame(0.0, $call['rate_limit_waited_s']);
        $this->assertArrayNotHasKey('phase', $call);

        // The fallback's «answered» line carries the same fields on top of its own.
        $answered = $this->contexts('Mida provider answered');
        $this->assertCount(1, $answered);
        $this->assertSame('fireworks', $answered[0]['provider']);
        $this->assertSame('req-abc123', $answered[0]['request_id']);
        $this->assertSame(850, $answered[0]['reasoning_tokens']);
        $this->assertIsInt($answered[0]['first_frame_ms']);

        $this->assertNoContentLogged();
    }

    public function test_every_429_wait_is_logged_without_a_budget(): void
    {
        Http::fakeSequence(self::FW_URL)
            ->push('{"error":{"message":"PROMPT_MARKER_7731"}}', 429, ['Retry-After' => '2', 'x-request-id' => 'req-429'])
            ->push($this->reasoningAndToolStream(), 200, $this->headers());

        $waits = [];
        $provider = new FireworksProvider(sleeper: function (float $s) use (&$waits) {
            $waits[] = $s;
        });
        $provider->chatStream($this->messages(), $this->tools(), fn () => null);
        $this->assertSame([2.0], $waits);

        $calls = $this->contexts('Mida provider call');
        $this->assertCount(2, $calls);
        $this->assertSame('rate_limited', $calls[0]['outcome']);
        $this->assertSame(429, $calls[0]['status']);
        $this->assertSame(2.0, $calls[0]['wait_s']);
        $this->assertSame(1, $calls[0]['rate_limited']);
        $this->assertSame('req-429', $calls[0]['request_id']);
        $this->assertSame('ok', $calls[1]['outcome']);
        $this->assertSame(2, $calls[1]['attempt']);
        $this->assertSame(1, $calls[1]['rate_limited']);
        $this->assertSame(2.0, $calls[1]['rate_limit_waited_s']);
        $this->assertSame(['attempts' => 2], array_intersect_key($provider->lastCallTelemetry(), ['attempts' => 0]));

        $this->assertNoContentLogged();
    }

    public function test_a_non_streamed_call_logs_usage_and_headers(): void
    {
        Http::fake([self::FW_URL => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ANSWER_MARKER_7731'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15, 'completion_tokens_details' => ['reasoning_tokens' => 3]],
        ], 200, ['x-request-id' => 'req-json'])]);

        (new FireworksProvider(sleeper: fn () => null))->chat($this->messages());

        $call = $this->contexts('Mida provider call')[0];
        $this->assertSame('ok', $call['outcome']);
        $this->assertFalse($call['streaming']);
        $this->assertSame(3, $call['reasoning_tokens']);
        $this->assertSame('stop', $call['finish_reason']);
        $this->assertSame('req-json', $call['request_id']);
        $this->assertIsInt($call['headers_ms']);
        $this->assertNoContentLogged();
    }

    public function test_a_turn_cut_mid_stream_says_so(): void
    {
        Http::fake([self::FW_URL => Http::response($this->reasoningAndToolStream(), 200, $this->headers())]);

        $cut = false;
        $provider = (new MidaFallbackProvider([new FireworksProvider(sleeper: fn () => null)]))
            ->withTurnBudget(microtime(true) + 60, function () use (&$cut): void {
                if ($cut) {
                    throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
                }
            });

        try {
            $provider->chatStream($this->messages(), $this->tools(), function () use (&$cut): void {
                $cut = true;
            });
            $this->fail('expected the turn to be cut');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('demorou demasiado', $e->getMessage());
        }

        $call = $this->contexts('Mida provider call')[0];
        $this->assertSame('failed', $call['outcome']);
        $this->assertSame('stream', $call['phase']);
        $this->assertSame(RuntimeException::class, $call['exception']);
        $this->assertIsInt($call['first_content_ms']);

        $failed = $this->contexts('Mida provider failed');
        $this->assertCount(1, $failed);
        $this->assertSame('stream', $failed[0]['phase']);
        $this->assertSame('fireworks', $failed[0]['provider']);
        $this->assertNoContentLogged();
    }

    public function test_a_turn_cut_during_a_429_wait_says_so(): void
    {
        Http::fake([self::FW_URL => Http::response('{"error":{}}', 429, ['Retry-After' => '3'])]);

        $provider = (new FireworksProvider(sleeper: function (): void {
            throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
        }))->withTurnBudget(microtime(true) + 60, fn () => null);

        try {
            $provider->chatStream($this->messages(), $this->tools(), fn () => null);
            $this->fail('expected the turn to be cut');
        } catch (RuntimeException) {
        }

        $calls = $this->contexts('Mida provider call');
        $this->assertSame(['rate_limited', 'failed'], array_column($calls, 'outcome'));
        $this->assertSame('rate_limit_wait', $calls[1]['phase']);
        $this->assertSame(1, $calls[1]['rate_limited']);
        $this->assertNoContentLogged();
    }

    public function test_a_call_that_never_got_headers_says_so(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out'));

        try {
            (new FireworksProvider(sleeper: fn () => null))->withTurnBudget(microtime(true) + 60, fn () => null)
                ->chatStream($this->messages(), $this->tools(), fn () => null);
            $this->fail('expected failure');
        } catch (RuntimeException) {
        }

        $call = $this->contexts('Mida provider call')[0];
        $this->assertSame('failed', $call['outcome']);
        $this->assertSame('headers', $call['phase']);
        $this->assertArrayNotHasKey('headers_ms', $call);
        $this->assertNoContentLogged();
    }
}
