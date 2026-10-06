<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AzureEmailSummaryPrivacyTest extends TestCase
{
    public function test_prompt_arguments_are_not_present_in_provider_exception_trace(): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        Log::spy();
        Http::fake(fn () => throw new ConnectionException('CUSTOMER_SECRET_MARKER_847291'));
        try {
            (new AzureOpenAIProvider)->chat([['role' => 'user', 'content' => 'CUSTOMER_SECRET_MARKER_847291']]);
            $this->fail('Expected connection failure');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('CUSTOMER_SECRET_MARKER_847291', json_encode($e->getTrace(), JSON_THROW_ON_ERROR));
            $this->assertNull($e->getPrevious());
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.mida.azure', [
            'endpoint' => 'https://azure.test',
            'deployment' => 'test',
            'api_version' => '2024-10-21',
            'api_key' => 'synthetic-key',
        ]);
        config()->set('services.mida.max_tokens', 100);
        config()->set('services.mida.temperature', 0);
    }

    public function test_http_error_body_is_never_logged(): void
    {
        Log::spy();
        Http::fake(fn () => Http::response(['error' => ['message' => 'SECRET_EMAIL_BODY']], 500));

        try {
            (new AzureOpenAIProvider)->chat([]);
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString('SECRET_EMAIL_BODY', $e->getMessage());
        }

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) {
            return $message === 'Mida Azure OpenAI error'
                && ! str_contains(json_encode($context), 'SECRET_EMAIL_BODY');
        })->once();
    }

    public function test_connection_exception_message_is_never_logged_or_chained(): void
    {
        Log::spy();
        Http::fake(fn () => throw new ConnectionException('SECRET_CONNECTION_EMAIL_BODY'));

        try {
            (new AzureOpenAIProvider)->chat([]);
            $this->fail('Expected connection failure');
        } catch (\Throwable $e) {
            $this->assertSame(AzureOpenAIProvider::UNREACHABLE_MESSAGE, $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) {
            return $message === 'Mida Azure OpenAI connection failed'
                && ! str_contains(json_encode($context), 'SECRET_CONNECTION_EMAIL_BODY');
        })->once();
    }

    public function test_response_format_rejection_logs_no_response_body(): void
    {
        Log::spy();
        Http::fakeSequence()
            ->push(['error' => ['message' => 'SECRET_RESPONSE_FORMAT_BODY: response_format json_object']], 400)
            ->push(['choices' => [['message' => ['content' => 'ok']]]], 200);

        $result = (new AzureOpenAIProvider(responseFormat: ['type' => 'json_object']))->chat([]);

        $this->assertSame('ok', $result['content']);
        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) {
            return str_contains($message, 'rejected response_format')
                && ! str_contains(json_encode($context), 'SECRET_RESPONSE_FORMAT_BODY');
        })->once();
    }
}
