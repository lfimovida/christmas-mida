<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\FireworksProvider;
use App\Services\Mida\MidaFallbackProvider;
use App\Services\Mida\MidaProviderException;
use App\Services\Mida\MidaProviderFactory;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\Tickets\MidaTicketSuggestionService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-100059 — Fireworks AI as a configurable provider for Mida's text features.
 *
 * Only synthetic prompts; no database — the providers only talk HTTP.
 */
class MidaFireworksProviderTest extends TestCase
{
    private const FW = 'https://api.fireworks.test/inference/v1';

    private const FW_URL = 'api.fireworks.test/*';

    private const AZURE_URL = 'example-openai.azure.com/*';

    private const DEEPSEEK = 'accounts/fireworks/models/deepseek-v4p1-flash';

    private const GLM = 'accounts/fireworks/models/glm-5p3-flash';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mida.azure', [
            'endpoint' => 'https://example-openai.azure.com',
            'api_key' => 'azure-test-key',
            'deployment' => 'gpt-test',
            'api_version' => '2024-10-21',
            'embedding_deployment' => 'emb',
        ]);
        config()->set('services.mida.fireworks', [
            'api_key' => 'fw-test-key',
            'base_url' => self::FW.'/',
            'model' => self::DEEPSEEK,
            'fallback_model' => '',
            'timeout' => 60,
            'stream_timeout' => 120,
            'connect_timeout' => 10,
        ]);
        config()->set('services.mida.provider', 'fireworks');
        config()->set('services.mida.fallback_azure', false);
        config()->set('services.mida.max_tokens', 512);
        config()->set('services.mida.temperature', 0.4);
        Http::preventStrayRequests();
    }

    private function tools(): array
    {
        return [[
            'type' => 'function',
            'function' => [
                'name' => 'get_weather',
                'description' => 'Synthetic tool.',
                'parameters' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
            ],
        ]];
    }

    private function ok(string $content = 'Olá.', array $toolCalls = []): array
    {
        $message = ['role' => 'assistant', 'content' => $content];
        if ($toolCalls !== []) {
            $message['tool_calls'] = $toolCalls;
        }

        return [
            'choices' => [['message' => $message, 'finish_reason' => $toolCalls !== [] ? 'tool_calls' : 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ];
    }

    private function sse(array $chunks): string
    {
        $body = '';
        foreach ($chunks as $chunk) {
            $body .= 'data: '.json_encode($chunk, JSON_UNESCAPED_UNICODE)."\n\n";
        }

        return $body."data: [DONE]\n\n";
    }

    /** Fireworks with no 429 waits, so the tests never sleep. */
    private function fireworks(?string $model = null): FireworksProvider
    {
        return new FireworksProvider(modelOverride: $model, sleeper: fn () => null);
    }

    // ---------------------------------------------------------- request shape --

    public function test_request_goes_to_fireworks_with_bearer_auth_model_and_tools(): void
    {
        Http::fake([self::FW_URL => Http::response($this->ok())]);

        $result = $this->fireworks()->chat([['role' => 'user', 'content' => 'olá']], $this->tools());

        $this->assertSame('Olá.', $result['content']);
        $this->assertSame(15, $result['total_tokens']);
        Http::assertSent(function (Request $request) {
            return $request->url() === self::FW.'/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer fw-test-key')
                && ! $request->hasHeader('api-key')
                && $request['model'] === self::DEEPSEEK
                && $request['tools'] === $this->tools()
                && $request['tool_choice'] === 'auto'
                && $request['max_tokens'] === 512;
        });
    }

    public function test_tool_calls_and_tool_results_round_trip(): void
    {
        Http::fake([self::FW_URL => Http::sequence()
            ->push($this->ok('', [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Lisboa"}']]]))
            ->push($this->ok('Está sol em Lisboa.'))]);

        $provider = $this->fireworks();
        $messages = [['role' => 'user', 'content' => 'Tempo em Lisboa?']];
        $first = $provider->chat($messages, $this->tools());

        $this->assertSame('tool_calls', $first['finish_reason']);
        $this->assertSame([['id' => 'call_1', 'name' => 'get_weather', 'arguments' => '{"city":"Lisboa"}']], $first['tool_calls']);

        // The shape MidaChatService sends back: assistant tool_calls + tool result.
        $messages[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
            'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Lisboa"}'],
        ]]];
        $messages[] = ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"sky":"sun"}'];
        $second = $provider->chat($messages, $this->tools());

        $this->assertSame('Está sol em Lisboa.', $second['content']);
        $sent = Http::recorded()[1][0]->data()['messages'];
        $this->assertSame('call_1', $sent[2]['tool_call_id']);
        $this->assertSame('get_weather', $sent[1]['tool_calls'][0]['function']['name']);
    }

    public function test_streaming_reassembles_fragmented_tool_calls(): void
    {
        Http::fake([self::FW_URL => Http::response($this->sse([
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_9', 'function' => ['name' => 'get_weather', 'arguments' => '']]]], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '{"city":']]]], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"Porto"}']]]], 'finish_reason' => 'tool_calls']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10]],
        ]))]);

        $result = $this->fireworks()->chatStream([['role' => 'user', 'content' => 'x']], $this->tools(), fn () => null);

        $this->assertSame([['id' => 'call_9', 'name' => 'get_weather', 'arguments' => '{"city":"Porto"}']], $result['tool_calls']);
        $this->assertSame(10, $result['total_tokens']);
        Http::assertSent(fn (Request $r) => $r['stream'] === true && $r['model'] === self::DEEPSEEK);
    }

    /** Fireworks ends its streams with [DONE] too: a cut stream is a provider failure, not a tool call. */
    public function test_a_streamed_tool_call_cut_before_its_terminal_frame_is_a_provider_failure(): void
    {
        $cut = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_9', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":']]]], 'finish_reason' => null]]])."\n\n";
        Http::fake([self::FW_URL => Http::response($cut)]);

        try {
            $this->fireworks()->chatStream([['role' => 'user', 'content' => 'x']], $this->tools(), fn () => null);
            $this->fail('A cut stream must not return its half-assembled tool call.');
        } catch (MidaProviderException $e) {
            $this->assertSame(AzureOpenAIProvider::TRUNCATED_STREAM_MESSAGE, $e->getMessage());
        }
    }

    public function test_missing_key_fails_closed_without_a_request(): void
    {
        config()->set('services.mida.fireworks.api_key', '');
        Http::fake();

        try {
            $this->fireworks()->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame(FireworksProvider::NOT_CONFIGURED_MESSAGE, $e->getMessage());
        }
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------- error mapping --

    public function test_429_retries_then_maps_to_provider_exception(): void
    {
        Http::fake([self::FW_URL => Http::response(['error' => ['message' => 'rate limited']], 429, ['Retry-After' => '1'])]);

        try {
            $this->fireworks()->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (MidaProviderException $e) {
            $this->assertSame(429, $e->status);
        }
        Http::assertSentCount(3);
    }

    public function test_5xx_maps_to_provider_exception_without_logging_the_body(): void
    {
        Log::spy();
        Http::fake([self::FW_URL => Http::response(['error' => ['message' => 'SYNTHETIC_BODY_MARKER']], 503)]);

        try {
            $this->fireworks()->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (MidaProviderException $e) {
            $this->assertSame(503, $e->status);
            $this->assertStringNotContainsString('SYNTHETIC_BODY_MARKER', $e->getMessage());
        }
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === 'Mida Fireworks error'
            && $context['status'] === 503 && ! str_contains(json_encode($context), 'SYNTHETIC_BODY_MARKER'))->once();
    }

    public function test_timeout_maps_to_the_unreachable_message(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        try {
            $this->fireworks()->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::UNREACHABLE_MESSAGE, $e->getMessage());
        }
    }

    public function test_context_overflow_without_azure_code_maps_to_the_context_message(): void
    {
        Http::fake([self::FW_URL => Http::response(['error' => ['message' => 'The prompt is too long: 200000, model maximum context length: 163840']], 400)]);

        try {
            $this->fireworks()->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (MidaProviderException $e) {
            $this->assertSame(AzureOpenAIProvider::CONTEXT_EXCEEDED_MESSAGE, $e->getMessage());
        }
    }

    public function test_the_fireworks_key_is_never_logged_nor_in_an_error(): void
    {
        $key = 'fw-SECRET-KEY-MARKER-761';
        config()->set('services.mida.fireworks.api_key', $key);
        config()->set('services.mida.fallback_model', '');
        config()->set('services.mida.fallback_azure', true);
        $logged = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        $errors = [];
        $attempt = function (callable $fake, ?object $provider = null) use (&$errors) {
            Http::fake($fake);
            try {
                ($provider ?? $this->fireworks())->chat([['role' => 'user', 'content' => 'x']]);
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage().' '.$e;
            }
        };

        $attempt(fn () => Http::response(['error' => ['message' => 'down']], 503));
        $attempt(fn () => Http::response(['error' => ['message' => 'slow']], 429));
        $attempt(fn () => throw new ConnectionException('cURL error 28: timed out'));
        $attempt(fn () => Http::response(['error' => ['message' => 'bad']], 400));
        // The fallback chain logs who failed and who answered.
        $attempt(fn (Request $r) => str_contains($r->url(), 'fireworks')
            ? Http::response(['error' => ['message' => 'down']], 503)
            : Http::response($this->ok()), MidaProviderFactory::make('fireworks'));

        $this->assertNotEmpty($logged);
        $this->assertNotEmpty($errors);
        foreach (array_merge($logged, $errors) as $line) {
            $this->assertStringNotContainsString($key, $line);
        }
        // The provider object itself, as a log context or a dump would show it
        // (built as the factory builds it: the test's sleeper would drag the
        // whole test case, config included, into the dump).
        $this->assertStringNotContainsString($key, print_r(new FireworksProvider, true));
        $this->assertStringNotContainsString($key, print_r(MidaProviderFactory::make('fireworks'), true));
    }

    // -------------------------------------------------------- provider switch --

    public function test_default_and_unknown_values_stay_on_azure(): void
    {
        $this->assertInstanceOf(AzureOpenAIProvider::class, MidaProviderFactory::make('azure'));
        $this->assertNotInstanceOf(FireworksProvider::class, MidaProviderFactory::make('azure'));
        $this->assertNotInstanceOf(FireworksProvider::class, MidaProviderFactory::make(''));
        $this->assertNotInstanceOf(FireworksProvider::class, MidaProviderFactory::make('fireworkz'));
    }

    public function test_chat_follows_mida_ai_provider_and_the_bare_contract_stays_on_azure(): void
    {
        $provider = $this->innerProvider(app(\App\Services\Mida\MidaChatService::class));
        $this->assertInstanceOf(MidaFallbackProvider::class, $provider);
        $this->assertSame('fireworks', $provider->name());
        $this->assertSame(self::DEEPSEEK, $provider->model());

        // #761 review, H2: injecting the bare contract must not follow the chat.
        $this->assertSame(AzureOpenAIProvider::class, app(MidaProvider::class)::class);

        config()->set('services.mida.provider', 'azure');
        $this->assertSame(AzureOpenAIProvider::class, $this->innerProvider(app(\App\Services\Mida\MidaChatService::class))::class);
    }

    public function test_email_summaries_and_ticket_drafts_keep_their_own_switch(): void
    {
        // Chat on Fireworks does NOT move the features that carry client data.
        config()->set('services.mida.email_summary_provider', 'azure');
        config()->set('services.mida.ticket_drafts_provider', 'azure');
        $this->assertSame('azure', $this->innerProvider(app(EmailAiSummarizer::class))->name());
        $this->assertSame('azure', $this->innerProvider(app(MidaTicketSuggestionService::class))->name());

        config()->set('services.mida.email_summary_provider', 'fireworks');
        config()->set('services.mida.ticket_drafts_provider', 'fireworks');
        $this->assertSame('fireworks', $this->innerProvider(app(EmailAiSummarizer::class))->name());
        $tickets = $this->innerProvider(app(MidaTicketSuggestionService::class));
        $this->assertSame('fireworks', $tickets->name());

        // The ticket options (JSON mode, 700 tokens, no retry) apply to Fireworks too.
        Http::fake([self::FW_URL => Http::response($this->ok('{}'))]);
        $tickets->chat([['role' => 'user', 'content' => 'devolve JSON']]);
        Http::assertSent(fn (Request $r) => $r['response_format'] === ['type' => 'json_object'] && $r['max_tokens'] === 512);
    }

    /** LF-100612 — the FINE follows MIDA_FINE_PROVIDER, never the chat's switch. */
    public function test_fine_extraction_follows_its_own_switch(): void
    {
        config()->set('services.mida.fine_provider', 'azure');
        $fine = app(\App\Services\Fine\FineExtractionService::class);
        $this->assertSame('azure', $this->innerProvider($fine)->name(), 'chat on Fireworks does not move the FINE');

        config()->set('services.mida.provider', 'azure');
        config()->set('services.mida.fine_provider', 'fireworks');
        $fine = app(\App\Services\Fine\FineExtractionService::class);
        $this->assertSame('fireworks', $this->innerProvider($fine)->name());
    }

    private function innerProvider(object $service): MidaProvider
    {
        foreach ((new \ReflectionObject($service))->getProperties() as $property) {
            $value = $property->getValue($service);
            if ($value instanceof MidaProvider) {
                return $value;
            }
        }
        $this->fail('no provider on '.$service::class);
    }

    // --------------------------------------------------------------- fallback --

    public function test_no_azure_fallback_by_default(): void
    {
        Http::fake([
            self::FW_URL => Http::response(['error' => ['message' => 'down']], 503),
            self::AZURE_URL => Http::response($this->ok('azure')),
        ]);

        $this->expectException(MidaProviderException::class);
        try {
            MidaProviderFactory::make('fireworks')->chat([['role' => 'user', 'content' => 'x']]);
        } finally {
            Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'azure.com'));
        }
    }

    public function test_azure_fallback_when_enabled_and_logs_who_answered(): void
    {
        config()->set('services.mida.fallback_azure', true);
        Log::spy();
        Http::fake([
            self::FW_URL => Http::response(['error' => ['message' => 'down']], 503),
            self::AZURE_URL => Http::response($this->ok('azure respondeu')),
        ]);

        $provider = MidaProviderFactory::make('fireworks');
        $result = $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('azure respondeu', $result['content']);
        $this->assertSame('azure', $provider->answeredBy());
        $this->assertSame('gpt-test', $provider->model());
        $this->assertSame('fireworks', $provider->name());
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'Mida provider failed — falling back'
            && $c['from_provider'] === 'fireworks' && $c['to_provider'] === 'azure' && $c['status'] === 503)->once();
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c) => $m === 'Mida provider answered'
            && $c['provider'] === 'azure' && $c['model'] === 'gpt-test' && $c['fallback'] === true)->once();
    }

    public function test_azure_fallback_is_skipped_when_azure_is_not_configured(): void
    {
        config()->set('services.mida.fallback_azure', true);
        config()->set('services.mida.azure.api_key', null);

        $this->assertCount(1, MidaProviderFactory::make('fireworks')->legs());
    }

    public function test_fallback_model_is_tried_before_azure(): void
    {
        config()->set('services.mida.fireworks.fallback_model', self::GLM);
        config()->set('services.mida.fallback_azure', true);
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'azure.com')) {
                return Http::response($this->ok('azure'));
            }

            return $request['model'] === self::GLM
                ? Http::response($this->ok('glm'))
                : Http::response(['error' => ['message' => 'down']], 500);
        });

        $provider = MidaProviderFactory::make('fireworks');
        $this->assertCount(3, $provider->legs());
        $result = $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('glm', $result['content']);
        $this->assertSame(self::GLM, $provider->model());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'azure.com'));
    }

    public function test_a_turn_timeout_is_not_a_reason_to_fall_back(): void
    {
        config()->set('services.mida.fallback_azure', true);
        Http::fake([self::AZURE_URL => Http::response($this->ok('azure'))]);
        $provider = MidaProviderFactory::make('fireworks')->withTurnBudget(microtime(true) - 1, fn () => null);

        try {
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_stream_that_already_emitted_text_never_falls_back(): void
    {
        config()->set('services.mida.fallback_azure', true);
        // Fireworks emits a delta, then the body breaks off with no usable end:
        // simulate by making the stream callback fail after the first delta.
        Http::fake([
            self::FW_URL => Http::response($this->sse([
                ['choices' => [['index' => 0, 'delta' => ['content' => 'Parte '], 'finish_reason' => null]]],
            ])),
            self::AZURE_URL => Http::response($this->ok('azure')),
        ]);

        $seen = [];
        try {
            MidaProviderFactory::make('fireworks')->chatStream([['role' => 'user', 'content' => 'x']], [], function (string $t) use (&$seen) {
                $seen[] = $t;
                throw new MidaProviderException('synthetic mid-stream failure', 502);
            });
            $this->fail('expected failure');
        } catch (MidaProviderException $e) {
            $this->assertSame(502, $e->status);
        }
        $this->assertSame(['Parte '], $seen);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'azure.com'));
    }

    public function test_a_stream_that_failed_before_any_text_falls_back(): void
    {
        config()->set('services.mida.fallback_azure', true);
        Http::fake([
            self::FW_URL => Http::response(['error' => ['message' => 'down']], 502),
            self::AZURE_URL => Http::response($this->sse([
                ['choices' => [['index' => 0, 'delta' => ['content' => 'do Azure'], 'finish_reason' => 'stop']]],
            ])),
        ]);

        $seen = [];
        $result = MidaProviderFactory::make('fireworks')->chatStream([['role' => 'user', 'content' => 'x']], [], function (string $t) use (&$seen) {
            $seen[] = $t;
        });

        $this->assertSame(['do Azure'], $seen);
        $this->assertSame('do Azure', $result['content']);
    }
}
