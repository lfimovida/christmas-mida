<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-1165 — 09/09, produção: «O serviço de IA não devolveu um resultado válido
 * para a FINE», três vezes seguidas, na mesma FINE da CGD com vários cenários.
 * O log mostrava um JSON perfeitamente formado a começar — e a parar a meio: a
 * extração usava o provider da Mida com o limite de resposta da Mida (2048
 * tokens). Estes testes fixam (a) que a FINE tem o seu próprio limite, (b) que
 * a Mida continua com o seu, e (c) que uma resposta cortada dá um erro que diz
 * o que aconteceu, em vez do genérico.
 */
class FineExtractionOutputLimitTest extends TestCase
{
    private function azureConfig(): void
    {
        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
            'services.mida.max_tokens' => 2048,
            'services.fine.max_tokens' => 16000,
        ]);
    }

    private function fakeAzure(): void
    {
        Http::fake([
            'example.openai.azure.com/*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => '{"fields":{}}'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ]),
        ]);
    }

    private function sentMaxTokens(): ?int
    {
        $sent = null;
        Http::assertSent(function ($request) use (&$sent) {
            $sent = $request->data()['max_tokens'] ?? null;

            return true;
        });

        return $sent;
    }

    public function test_o_provider_da_fine_envia_o_seu_proprio_limite_de_resposta(): void
    {
        $this->azureConfig();
        $this->fakeAzure();

        $service = app(FineExtractionService::class);
        $provider = (new \ReflectionProperty($service, 'provider'))->getValue($service);
        $this->assertInstanceOf(AzureOpenAIProvider::class, $provider);

        $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame(16000, $this->sentMaxTokens(), 'a extração da FINE tem de pedir o limite FINE_MAX_TOKENS, não o da Mida');
    }

    public function test_a_mida_continua_com_o_seu_limite(): void
    {
        $this->azureConfig();
        $this->fakeAzure();

        app(MidaProvider::class)->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame(2048, $this->sentMaxTokens());
    }

    public function test_uma_resposta_cortada_pelo_limite_da_um_erro_que_diz_o_que_aconteceu(): void
    {
        $dir = sys_get_temp_dir() . '/fine-limit-' . uniqid();
        mkdir($dir, 0700, true);
        $stub = $dir . '/pdftotext';
        file_put_contents($stub, "#!/bin/bash\necho 'FINE Caixa Geral de Depósitos — Taxa mista'\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        $provider = new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array
            {
                // O que o Azure devolve quando esgota max_tokens: JSON a meio.
                return [
                    'content' => "{\n  \"fields\": {\n    \"mutuante_nome\": { \"value\": \"Caixa Geral de Depósitos, S.A.\", \"confidence\": 1 },\n    \"cenarios\": [\n      {\n        \"tipo_cenario\": { \"value\": \"mista\", \"confidence\": 1 },\n        \"taxa_fixa",
                    'tool_calls' => [],
                    'finish_reason' => 'length',
                    'prompt_tokens' => 30000,
                    'completion_tokens' => 2048,
                    'total_tokens' => 32048,
                ];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        $service = new FineExtractionService($provider, new FineFieldMapper());

        try {
            $service->extractFromPdf($pdf);
            $this->fail('uma resposta cortada tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cortada', $e->getMessage());
            $this->assertStringContainsString('FINE_MAX_TOKENS', $e->getMessage());
            $this->assertStringNotContainsString('não devolveu um resultado válido', $e->getMessage());
        } finally {
            @unlink($stub);
            @unlink($pdf);
            @rmdir($dir);
        }
    }
}
