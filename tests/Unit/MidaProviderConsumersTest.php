<?php

namespace Tests\Unit;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineReportWriter;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\FireworksProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFallbackProvider;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\ProcessEmail\ProcessEmailSummarizer;
use App\Services\RealEstateCpcvClauseWriter;
use App\Services\RealEstateListingTextWriter;
use App\Services\Tickets\MidaTicketSuggestionService;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-100059 (H2 of the #761 review) — which AI provider each consumer answers
 * with, under MIXED switches. Only the Mida chat follows MIDA_AI_PROVIDER;
 * email/process summaries follow MIDA_EMAIL_SUMMARY_PROVIDER, ticket drafts
 * MIDA_TICKET_DRAFTS_PROVIDER, the FINE extraction MIDA_FINE_PROVIDER
 * (LF-100612), and everything else stays on Azure.
 *
 * The expected map is written out here on purpose, apart from
 * MidaProviderFactory::CONSUMERS: the test is the spec, the factory the code.
 * No database: the services are only built, never run against data.
 */
class MidaProviderConsumersTest extends TestCase
{
    /** consumer => the switch it follows (null = always Azure). */
    private const EXPECTED = [
        MidaChatService::class => 'services.mida.provider',
        EmailAiSummarizer::class => 'services.mida.email_summary_provider',
        ProcessEmailSummarizer::class => 'services.mida.email_summary_provider',
        MidaTicketSuggestionService::class => 'services.mida.ticket_drafts_provider',
        \App\Services\ProcessEmail\EmailTriageSuggester::class => 'services.mida.triage_provider',
        RealEstateCpcvClauseWriter::class => 'services.mida.real_estate_text_provider',
        RealEstateListingTextWriter::class => 'services.mida.real_estate_text_provider',
        FineExtractionService::class => 'services.mida.fine_provider',
        FineReportWriter::class => 'services.mida.fine_report_provider',
        // LF-1656 — documentos da contabilidade (LF-1846: Azure por omissão).
        \App\Services\Accounting\AccountingDocumentReader::class => 'services.mida.vision_accounting_provider',
    ];

    private const SWITCHES = [
        'services.mida.provider',
        'services.mida.email_summary_provider',
        'services.mida.ticket_drafts_provider',
        'services.mida.fine_provider',
        'services.mida.triage_provider',
        'services.mida.real_estate_text_provider',
        'services.mida.fine_report_provider',
        'services.mida.vision_accounting_provider',
    ];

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
            'base_url' => 'https://api.fireworks.test/inference/v1',
            'model' => 'accounts/fireworks/models/deepseek-v4p1-flash',
            'fallback_model' => '',
            'timeout' => 60,
            'stream_timeout' => 120,
            'connect_timeout' => 10,
        ]);
        config()->set('services.mida.fallback_azure', false);
        Http::preventStrayRequests();
    }

    /** One switch on Fireworks, the other two on Azure — each in turn, plus all on Fireworks. */
    public static function mixedEnvironments(): array
    {
        return [
            'only the chat on fireworks' => [['services.mida.provider']],
            'only email summaries on fireworks' => [['services.mida.email_summary_provider']],
            'only ticket drafts on fireworks' => [['services.mida.ticket_drafts_provider']],
            'only the FINE on fireworks' => [['services.mida.fine_provider']],
            'only the triage on fireworks' => [['services.mida.triage_provider']],
            'only the real-estate writers on fireworks' => [['services.mida.real_estate_text_provider']],
            'only the FINE report on fireworks' => [['services.mida.fine_report_provider']],
            'only accounting documents on fireworks' => [['services.mida.vision_accounting_provider']],
            'every switch on fireworks' => [self::SWITCHES],
        ];
    }

    #[DataProvider('mixedEnvironments')]
    public function test_each_consumer_follows_only_its_own_switch(array $onFireworks): void
    {
        foreach (self::SWITCHES as $switch) {
            config()->set($switch, in_array($switch, $onFireworks, true) ? 'fireworks' : 'azure');
        }

        foreach (self::EXPECTED as $consumer => $switch) {
            $expected = $switch !== null && in_array($switch, $onFireworks, true) ? 'fireworks' : 'azure';
            $provider = $this->providerOf(app($consumer));

            $this->assertSame($expected, $provider->name(), $consumer.' answered with the wrong provider');
            if ($expected === 'azure') {
                $this->assertNotInstanceOf(FireworksProvider::class, $provider, $consumer);
                $this->assertNotInstanceOf(MidaFallbackProvider::class, $provider, $consumer);
            }
        }
    }

    /** The review's exact scenario: chat on Fireworks, email summaries pinned to Azure. */
    public function test_process_email_bodies_stay_on_azure_when_only_the_chat_moves(): void
    {
        config()->set('services.mida.provider', 'fireworks');
        config()->set('services.mida.email_summary_provider', 'azure');
        config()->set('services.mida.ticket_drafts_provider', 'azure');

        foreach ([ProcessEmailSummarizer::class, RealEstateCpcvClauseWriter::class, RealEstateListingTextWriter::class] as $consumer) {
            Http::fake([
                'example-openai.azure.com/*' => Http::response([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
                ]),
            ]);
            $this->providerOf(app($consumer))->chat([['role' => 'user', 'content' => 'SYNTHETIC_CLIENT_TEXT']]);

            Http::assertSent(fn (Request $r) => str_contains($r->url(), 'example-openai.azure.com'));
            Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'fireworks'));
        }
    }

    /** Any service that injects the bare contract without declaring a feature gets Azure. */
    public function test_an_undeclared_consumer_of_the_contract_gets_azure(): void
    {
        foreach (self::SWITCHES as $switch) {
            config()->set($switch, 'fireworks');
        }

        $provider = app(MidaProvider::class);
        $this->assertInstanceOf(AzureOpenAIProvider::class, $provider);
        $this->assertNotInstanceOf(FireworksProvider::class, $provider);
        $this->assertSame('azure', $provider->name());
    }

    /** Fail closed: Fireworks chosen but without a key errors, it never quietly asks Azure. */
    public function test_fireworks_without_a_key_errors_instead_of_using_azure(): void
    {
        config()->set('services.mida.email_summary_provider', 'fireworks');
        config()->set('services.mida.fireworks.api_key', '');
        config()->set('services.mida.fallback_azure', true);
        Http::fake();

        try {
            $this->providerOf(app(ProcessEmailSummarizer::class))->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame(FireworksProvider::NOT_CONFIGURED_MESSAGE, $e->getMessage());
        }
        Http::assertNothingSent();
    }

    /** Fail closed the other way: an Azure-pinned writer without Azure keys never asks Fireworks. */
    public function test_an_azure_pinned_writer_without_azure_keys_never_asks_fireworks(): void
    {
        config()->set('services.mida.provider', 'fireworks');
        config()->set('services.mida.azure.api_key', '');
        Http::fake();

        try {
            $this->providerOf(app(RealEstateListingTextWriter::class))->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (RuntimeException) {
            // whatever Azure says when unconfigured — the point is no request at all
        }
        Http::assertNothingSent();
    }

    private function providerOf(object $service): MidaProvider
    {
        foreach ((new \ReflectionObject($service))->getProperties() as $property) {
            $value = $property->getValue($service);
            if ($value instanceof MidaProvider) {
                return $value;
            }
        }
        $this->fail('no provider on '.$service::class);
    }
}
