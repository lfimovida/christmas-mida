<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\FireworksProvider;
use App\Services\Mida\OpenAiCompatibleProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-101015 — gpt-5 / o-series Azure deployments answer HTTP 400 to `max_tokens` and
 * `temperature`; they take `max_completion_tokens` (reasoning included). Found while
 * comparing models for Mida: without this, switching MIDA_AZURE_DEPLOYMENT to gpt-5.4
 * breaks every turn. Synthetic prompts only; no database.
 */
class MidaAzureReasoningParamsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.mida.azure', [
            'endpoint' => 'https://example-openai.azure.com',
            'api_key' => 'azure-test-key',
            'deployment' => 'gpt-4-1',
            'api_version' => '2025-04-01-preview',
            'embedding_deployment' => 'emb',
            'reasoning_params' => 'auto',
        ]);
        config()->set('services.mida.fireworks', [
            'api_key' => 'fw-test-key',
            'base_url' => 'https://api.fireworks.test/inference/v1/',
            'model' => 'accounts/fireworks/models/deepseek-v4p1-flash',
            'fallback_model' => '',
            'timeout' => 60,
            'stream_timeout' => 120,
            'connect_timeout' => 10,
        ]);
        config()->set('services.mida.max_tokens', 2048);
        config()->set('services.mida.temperature', 0.4);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Olá.'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    }

    private function sentBody(): array
    {
        $bodies = [];
        Http::assertSent(function (Request $request) use (&$bodies) {
            $bodies[] = $request->data();

            return true;
        });

        return end($bodies);
    }

    public function test_gpt_4_1_keeps_max_tokens_and_temperature(): void
    {
        (new AzureOpenAIProvider)->chat([['role' => 'user', 'content' => 'olá']]);

        $body = $this->sentBody();
        $this->assertSame(2048, $body['max_tokens']);
        $this->assertSame(0.4, $body['temperature']);
        $this->assertArrayNotHasKey('max_completion_tokens', $body);
    }

    #[DataProvider('reasoningDeployments')]
    public function test_reasoning_deployments_send_max_completion_tokens_and_no_temperature(string $deployment): void
    {
        config()->set('services.mida.azure.deployment', $deployment);

        (new AzureOpenAIProvider)->chat([['role' => 'user', 'content' => 'olá']]);

        $body = $this->sentBody();
        $this->assertArrayNotHasKey('max_tokens', $body);
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertSame(4096, $body['max_completion_tokens'], 'the budget also pays for reasoning: never below 4096');
    }

    public static function reasoningDeployments(): array
    {
        return [['gpt-5.4'], ['gpt-5.4-mini'], ['GPT-5'], ['o3-mini']];
    }

    public function test_the_setting_forces_either_way(): void
    {
        config()->set('services.mida.azure.deployment', 'my-custom-name');
        config()->set('services.mida.azure.reasoning_params', 'true');
        (new AzureOpenAIProvider)->chat([['role' => 'user', 'content' => 'olá']]);
        $this->assertArrayHasKey('max_completion_tokens', $this->sentBody());

        config()->set('services.mida.azure.deployment', 'gpt-5.4');
        config()->set('services.mida.azure.reasoning_params', 'false');
        (new AzureOpenAIProvider)->chat([['role' => 'user', 'content' => 'olá']]);
        $this->assertArrayHasKey('max_tokens', $this->sentBody());
    }

    public function test_fireworks_keeps_classic_parameters_even_with_a_gpt5_azure_deployment(): void
    {
        config()->set('services.mida.azure.deployment', 'gpt-5.4');

        (new FireworksProvider)->chat([['role' => 'user', 'content' => 'olá']]);

        $body = $this->sentBody();
        $this->assertSame(2048, $body['max_tokens']);
        $this->assertArrayNotHasKey('max_completion_tokens', $body);
    }

    public function test_a_feature_deployment_override_decides_by_the_deployment_called(): void
    {
        // LF-1846 merge-up: MIDA_<FEATURE>_MODEL on Azure calls another deployment
        // for one feature; the parameters follow the deployment actually called.
        (new AzureOpenAIProvider(deploymentOverride: 'gpt-5.4'))->chat([['role' => 'user', 'content' => 'olá']]);
        $this->assertArrayHasKey('max_completion_tokens', $this->sentBody());

        config()->set('services.mida.azure.deployment', 'gpt-5.4');
        (new AzureOpenAIProvider(deploymentOverride: 'gpt-4-1'))->chat([['role' => 'user', 'content' => 'olá']]);
        $body = $this->sentBody();
        $this->assertSame(2048, $body['max_tokens']);
        $this->assertArrayNotHasKey('max_completion_tokens', $body);
    }

    public function test_an_openai_compatible_host_keeps_classic_parameters(): void
    {
        config()->set('services.mida.azure.deployment', 'gpt-5.4');
        config()->set('services.mida.openai_compatible', ['api_key' => 'oc-test-key', 'base_url' => 'https://llm.example.test/v1', 'model' => 'gpt-5-like']);

        (new OpenAiCompatibleProvider)->chat([['role' => 'user', 'content' => 'olá']]);

        $body = $this->sentBody();
        $this->assertSame(2048, $body['max_tokens']);
        $this->assertArrayNotHasKey('max_completion_tokens', $body);
    }
}
