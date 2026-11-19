<?php

namespace Tests\Unit;

use App\Services\Mida\OpenAiCompatibleProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-101073 — Mistral Large through the OpenAI-compatible client. It answers
 * with `content` as a list of parts («thinking», then «text»), in the plain
 * reply and in the stream; one stream frame carries the last thinking part and
 * the first text part together. Before: the plain reply's content was an array
 * («Array to string conversion» in the email summary) and the stream lost the
 * first word of the answer (« consigo fazer isso»).
 *
 * Fixtures: real replies recorded 18/11 from api.mistral.ai (mistral-large-latest,
 * synthetic question about what a FINE is; middle stream frames trimmed).
 * No database.
 */
class MidaMistralContentPartsTest extends TestCase
{
    private const URL = 'api.mistral.test/*';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.mida.mistral', [
            'api_key' => 'mistral-test-key',
            'base_url' => 'https://api.mistral.test/v1/',
            'model' => 'mistral-large-latest',
            'fallback_model' => '',
            'timeout' => 60,
            'stream_timeout' => 120,
            'connect_timeout' => 10,
        ]);
        Http::preventStrayRequests();
    }

    private function provider(): OpenAiCompatibleProvider
    {
        return new OpenAiCompatibleProvider(sleeper: fn () => null, configKey: 'services.mida.mistral', providerName: 'mistral', providerLabel: 'Mistral');
    }

    private function messages(): array
    {
        return [['role' => 'user', 'content' => 'Consegues resumir o que é uma FINE de crédito habitação?']];
    }

    public function test_a_plain_reply_with_content_parts_returns_only_the_text_part_as_a_string(): void
    {
        Http::fake([self::URL => Http::response(file_get_contents(base_path('tests/fixtures/mida/mistral-large-plain.json')), 200)]);

        $result = $this->provider()->chat($this->messages());

        $this->assertIsString($result['content']);
        $this->assertStringStartsWith('A FINE (Ficha de Informação Normalizada Europeia)', $result['content']);
        $this->assertStringNotContainsString('O utilizador pede', $result['content'], 'the reasoning is never part of the answer');
    }

    public function test_the_stream_keeps_the_first_word_that_shares_a_frame_with_the_reasoning(): void
    {
        Http::fake([self::URL => Http::response(file_get_contents(base_path('tests/fixtures/mida/mistral-large-stream.sse')), 200, ['Content-Type' => 'text/event-stream'])]);
        $deltas = '';

        $result = $this->provider()->chatStream($this->messages(), [], function (string $d) use (&$deltas): void {
            $deltas .= $d;
        });

        $this->assertStringStartsWith('A FINE (Ficha de Informação Normal', $result['content']);
        $this->assertSame($result['content'], $deltas, 'what is shown live is what is kept');
        $this->assertStringNotContainsString('utilizador', $result['content']);
    }

    public function test_plain_string_content_is_unchanged(): void
    {
        Http::fake([self::URL => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Olá.'], 'finish_reason' => 'stop']]], 200)]);

        $this->assertSame('Olá.', $this->provider()->chat($this->messages())['content']);
    }
}
