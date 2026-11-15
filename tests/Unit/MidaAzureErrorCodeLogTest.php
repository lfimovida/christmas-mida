<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaProviderException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100895 — a 400 from Azure used to leave only «status 400» in the log, so
 * nobody could tell a content filter from a malformed request (DEV 15/11: a
 * Formando's ordinary follow-up got a 503 in both runs, cause unknowable).
 * The body stays out (it can echo the prompt); the machine codes and the names
 * of the filters that fired go in.
 *
 * No database: the provider only talks HTTP.
 */
class MidaAzureErrorCodeLogTest extends TestCase
{
    private const PROMPT_ECHO = 'Quanto tempo me falta para acabar a formação da Maria Silva';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mida.azure', [
            'endpoint' => 'https://example-openai.azure.com',
            'api_key' => 'test-key',
            'deployment' => 'gpt-test',
            'api_version' => '2024-10-21',
            'embedding_deployment' => 'emb',
        ]);
        config()->set('services.mida.max_tokens', 512);
        config()->set('services.mida.temperature', 0.4);
    }

    /** Azure's content-filter 400, with the prompt echoed in the message. */
    private function contentFilterBody(): array
    {
        return ['error' => [
            'code' => 'content_filter',
            'message' => 'The response was filtered due to the prompt: '.self::PROMPT_ECHO,
            'param' => 'prompt',
            'status' => 400,
            'innererror' => [
                'code' => 'ResponsibleAIPolicyViolation',
                'content_filter_result' => [
                    'hate' => ['filtered' => false, 'severity' => 'safe'],
                    'jailbreak' => ['filtered' => true, 'detected' => true],
                    'self_harm' => ['filtered' => false, 'severity' => 'safe'],
                    'sexual' => ['filtered' => false, 'severity' => 'safe'],
                    'violence' => ['filtered' => false, 'severity' => 'safe'],
                ],
            ],
        ]];
    }

    /** @return list<array{message: string, context: array}> */
    private function captureErrors(callable $run): array
    {
        $errors = [];
        Log::listen(function ($event) use (&$errors) {
            if ($event->level === 'error') {
                $errors[] = ['message' => $event->message, 'context' => $event->context];
            }
        });
        $run();

        return $errors;
    }

    public function test_a_content_filter_400_logs_the_codes_and_the_filter_names_but_never_the_prompt(): void
    {
        Http::fake(['*' => Http::response($this->contentFilterBody(), 400)]);

        foreach (['chat', 'stream'] as $path) {
            $caught = null;
            $errors = $this->captureErrors(function () use ($path, &$caught) {
                try {
                    $path === 'chat'
                        ? (new AzureOpenAIProvider())->chat([['role' => 'user', 'content' => self::PROMPT_ECHO]])
                        : (new AzureOpenAIProvider())->chatStream([['role' => 'user', 'content' => self::PROMPT_ECHO]], [], fn () => null);
                } catch (MidaProviderException $e) {
                    $caught = $e;
                }
            });

            $this->assertNotNull($caught, "Expected a MidaProviderException ({$path}).");
            $this->assertSame(400, $caught->status);
            $this->assertSame('ResponsibleAIPolicyViolation', $caught->errorCode, $path);

            $line = collect($errors)->firstWhere('message', 'Mida Azure OpenAI error');
            $this->assertNotNull($line, "The provider error line is logged ({$path}).");
            $this->assertSame('content_filter', $line['context']['error_code'] ?? null, $path);
            $this->assertSame('ResponsibleAIPolicyViolation', $line['context']['inner_error_code'] ?? null, $path);
            $this->assertSame(['jailbreak'], $line['context']['filtered'] ?? null, $path);

            $logged = json_encode($errors, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('Maria Silva', $logged, $path);
            $this->assertStringNotContainsString('filtered due to the prompt', $logged, $path);
        }
    }

    public function test_a_code_that_is_not_an_identifier_is_dropped(): void
    {
        $codes = AzureOpenAIProvider::safeErrorCodes(json_encode(['error' => [
            'code' => 'bad request: '.self::PROMPT_ECHO,
            'innererror' => ['code' => str_repeat('a', 65), 'content_filter_result' => 'jailbreak'],
        ]]));

        $this->assertSame(['code' => null, 'inner_code' => null, 'filtered' => []], $codes);
        $this->assertSame(['code' => null, 'inner_code' => null, 'filtered' => []], AzureOpenAIProvider::safeErrorCodes('<html>502</html>'));
        // t44 LOW-1: `$` alone accepts a trailing newline; the pattern is anchored with /D.
        $this->assertNull(AzureOpenAIProvider::safeErrorCodes(json_encode(['error' => ['code' => "content_filter\n"]]))['code']);
    }

    /** t44 LOW-2: the GlitchTip scrubber keeps an identifier-shaped mida.azure_code and drops anything else. */
    public function test_the_glitchtip_scrubber_keeps_only_an_identifier_shaped_azure_code(): void
    {
        foreach (['content_filter' => 'content_filter', "content_filter\n" => null, 'has space '.self::PROMPT_ECHO => null, str_repeat('a', 65) => null] as $code => $expected) {
            $event = \Sentry\Event::createEvent();
            $event->setMessage('Mida operation failed.');
            $event->setTags(['mida.kind' => 'provider', 'mida.azure_code' => $code]);

            $tags = MidaErrorReporter::boundedEvent($event)->getTags();

            $this->assertSame('provider', $tags['mida.kind'] ?? null);
            $this->assertSame($expected, $tags['mida.azure_code'] ?? null, json_encode($code));
        }
    }

    public function test_the_glitchtip_report_carries_the_code_tag_only_when_identifier_shaped(): void
    {
        foreach (['content_filter' => 'content_filter', 'not an identifier '.self::PROMPT_ECHO => null] as $code => $expected) {
            $errors = $this->captureErrors(fn () => app(MidaErrorReporter::class)->captureProviderFailure(
                new MidaProviderException('Falha ao contactar o serviço de IA (HTTP 400).', 400, $code), 'azure', 400, null, 7, false, $code,
            ));

            $line = collect($errors)->firstWhere('message', 'Mida provider failed');
            $this->assertNotNull($line);
            $this->assertSame($expected, $line['context']['mida.azure_code'] ?? null);
            $this->assertStringNotContainsString('Maria Silva', json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }
}
