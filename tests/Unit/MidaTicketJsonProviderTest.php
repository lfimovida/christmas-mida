<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Tickets\MidaTicketSuggestionService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MidaTicketJsonProviderTest extends TestCase
{
    private const URL = 'example.openai.azure.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
        ]);
        Http::preventStrayRequests();
    }

    private function ticketProvider(): AzureOpenAIProvider
    {
        $service = app(MidaTicketSuggestionService::class);
        $property = new \ReflectionProperty($service, 'provider');

        return $property->getValue($service);
    }

    private function ok(): array
    {
        return [
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ];
    }

    public function test_ticket_provider_requests_json_mode_once(): void
    {
        Http::fake([self::URL => Http::response($this->ok())]);

        $this->ticketProvider()->chat([['role' => 'user', 'content' => 'devolve JSON']]);

        $request = Http::recorded()[0][0];
        $this->assertSame(['type' => 'json_object'], $request->data()['response_format']);
        $this->assertSame(700, $request->data()['max_tokens']);
        Http::assertSentCount(1);
    }

    public function test_ticket_provider_respects_a_lower_configured_token_budget(): void
    {
        config(['services.mida.max_tokens' => 500]);
        Http::fake([self::URL => Http::response($this->ok())]);

        $this->ticketProvider()->chat([['role' => 'user', 'content' => 'devolve JSON']]);

        $this->assertSame(500, Http::recorded()[0][0]->data()['max_tokens']);
        Http::assertSentCount(1);
    }

    public function test_ticket_provider_does_not_fallback_after_json_mode_rejection(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['message' => 'response_format unsupported']], 400)]);

        $this->expectException(RuntimeException::class);
        try {
            $this->ticketProvider()->chat([['role' => 'user', 'content' => 'devolve JSON']]);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_ticket_provider_does_not_retry_rate_limits(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['message' => 'rate limited']], 429)]);

        $this->expectException(RuntimeException::class);
        try {
            $this->ticketProvider()->chat([['role' => 'user', 'content' => 'devolve JSON']]);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_ticket_provider_does_not_retry_transport_failures(): void
    {
        $calls = 0;
        Http::fake([self::URL => function () use (&$calls): never {
            $calls++;
            throw new ConnectionException('synthetic transport failure');
        }]);

        $this->expectException(RuntimeException::class);
        try {
            $this->ticketProvider()->chat([['role' => 'user', 'content' => 'devolve JSON']]);
        } finally {
            // A connection exception happens before Laravel records a sent request.
            Http::assertSentCount(0);
            $this->assertSame(1, $calls);
        }
    }

    public function test_generic_provider_keeps_free_form_payload(): void
    {
        Http::fake([self::URL => Http::response($this->ok())]);

        app(MidaProvider::class)->chat([['role' => 'user', 'content' => 'resumo']]);

        $this->assertArrayNotHasKey('response_format', Http::recorded()[0][0]->data());
        Http::assertSentCount(1);
    }
}
