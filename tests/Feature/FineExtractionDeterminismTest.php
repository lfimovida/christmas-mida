<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-100211 (N1) — stress test de 10/09: em 2 das 8 FINEs reais (BPI, Crédito
 * Agrícola) uma de três execuções devolveu outro spread/TAN, sempre com
 * confiança 1.0. Essas FINEs indicam cada taxa duas vezes — «spread base» e
 * «spread contratado» (depois da redução por produtos associados) — e o prompt
 * não dizia qual; a temperatura era a da Mida (0.4).
 *
 * Decisão (card LF-100211): o mapa leva o CONTRATADO. Fixa-se que (a) a chamada
 * da FINE vai com temperatura 0 e a da Mida fica com a sua, (b) o prompt manda
 * usar o contratado, de forma coerente, e (c) um texto com as duas leituras
 * chega inteiro ao modelo e a resposta contratada chega ao mapa.
 */
class FineExtractionDeterminismTest extends TestCase
{
    private const BOTH_SPREADS = <<<'TXT'
FICHA DE INFORMAÇÃO NORMALIZADA EUROPEIA (FINE)
1. Mutuante: Banco Exemplo Atlântico, S.A.
3. Montante do empréstimo: 200 000,00 EUR   Duração: 30 anos (360 meses)
4. Taxa de juro: variável, indexada à Euribor a 12 meses
   Spread base: 1,500 %                 TAN base: 3,850 %
   Redução do spread base (domiciliação de ordenado e seguros): 0,650 %
   Spread contratado: 0,850 %           TAN contratada: 3,200 %
6. Prestação mensal inicial: 865,02 EUR
TXT;

    public function test_the_fine_call_is_deterministic_and_mida_keeps_its_temperature(): void
    {
        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
            'services.mida.temperature' => 0.4,
            'services.fine.temperature' => 0.0,
        ]);
        Http::fake(['example.openai.azure.com/*' => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{"fields":{}}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ])]);

        $service = app(FineExtractionService::class);
        (new \ReflectionProperty($service, 'provider'))->getValue($service)->chat([['role' => 'system', 'content' => 'JSON']]);
        app(MidaProvider::class)->chat([['role' => 'user', 'content' => 'olá']]);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertSame(0, $sent[0]['temperature'] <=> 0.0, 'a FINE vai com temperatura 0');
        $this->assertEqualsWithDelta(0.4, $sent[1]['temperature'], 0.0001, 'a Mida fica com a sua');
    }

    public function test_an_empty_fine_temperature_env_resolves_to_zero(): void
    {
        $orig = getenv('FINE_TEMPERATURE');
        try {
            $_ENV['FINE_TEMPERATURE'] = '';
            $_SERVER['FINE_TEMPERATURE'] = '';
            putenv('FINE_TEMPERATURE=');
            $this->assertSame(0.0, (require config_path('services.php'))['fine']['temperature']);
        } finally {
            unset($_ENV['FINE_TEMPERATURE'], $_SERVER['FINE_TEMPERATURE']);
            $orig === false ? putenv('FINE_TEMPERATURE') : putenv('FINE_TEMPERATURE=' . $orig);
        }
    }

    public function test_the_prompt_takes_the_contracted_spread_and_tan_consistently(): void
    {
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))->invoke(app(FineExtractionService::class));

        $this->assertStringContainsString('Base e contratado', $prompt);
        $this->assertStringContainsString('Usa SEMPRE o valor CONTRATADO em spread,', $prompt);
        $this->assertStringContainsString('nunca a TAN contratada com o spread base', $prompt);
        $this->assertStringContainsString('spread em percentagem (Secção 4) — o CONTRATADO', $prompt);
    }

    /**
     * Revisão L-10: o teste abaixo tem um fake que devolve já o contratado, por
     * isso não pode falhar se a regra do prompt mudar. Este fake TEM as duas
     * leituras e segue o que o prompt do sistema manda; e o parágrafo da regra
     * fica fixado palavra a palavra.
     */
    public function test_a_model_that_follows_the_prompt_puts_the_contracted_values_on_the_map(): void
    {
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))->invoke(app(FineExtractionService::class));
        $this->assertStringContainsString(
            "Base e contratado: muitas FINEs indicam cada taxa DUAS vezes — um «spread base»\n"
            . "(ou TAN base, sem produtos associados) e um «spread contratado» (ou TAN\n"
            . "contratada, depois da «redução do spread base» por domiciliação de ordenado,\n"
            . "seguros, cartões ou outros produtos). Usa SEMPRE o valor CONTRATADO em spread,\n"
            . "tan e taxa_fixa_taxa, e usa-o de forma coerente em todos os campos do mesmo\n"
            . "cenário (nunca a TAN contratada com o spread base). Se o documento só tiver um\n"
            . "valor, usa esse.",
            $prompt
        );

        $dir = sys_get_temp_dir() . '/fine-n1b-' . uniqid();
        mkdir($dir, 0700, true);
        $fixture = $dir . '/text.txt';
        file_put_contents($fixture, self::BOTH_SPREADS);
        $stub = $dir . '/pdftotext';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($fixture) . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        $provider = new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array
            {
                // As duas leituras da FINE; escolhe a que o prompt do sistema pede.
                $readings = ['base' => ['spread' => 1.5, 'tan' => 3.85], 'contratado' => ['spread' => 0.85, 'tan' => 3.2]];
                $asked = str_contains($messages[0]['content'] ?? '', 'Usa SEMPRE o valor CONTRATADO') ? 'contratado'
                    : (str_contains($messages[0]['content'] ?? '', 'Usa SEMPRE o valor BASE') ? 'base' : 'base');
                $r = $readings[$asked];

                return ['content' => json_encode(['fields' => [
                    'mutuante_nome' => ['value' => 'Banco Exemplo Atlântico, S.A.', 'confidence' => 1],
                    'cenarios' => [[
                        'tipo_cenario' => ['value' => 'variavel_12m', 'confidence' => 1],
                        'montante_credito' => ['value' => 200000, 'confidence' => 1],
                        'spread' => ['value' => $r['spread'], 'confidence' => 1],
                        'tan' => ['value' => $r['tan'], 'confidence' => 1],
                    ]],
                ]]), 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'obedient-fake';
            }
        };

        try {
            $mapped = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf)['scenarios'][0]['mapped'];
            $this->assertSame('0,85%', $mapped['spread']['value']);
            $this->assertSame('3,2%', $mapped['euribor']['value']);
        } finally {
            @unlink($stub); @unlink($fixture); @unlink($pdf); @rmdir($dir);
        }
    }

    public function test_a_fine_quoting_base_and_contracted_reaches_the_model_whole_and_the_contracted_values_reach_the_map(): void
    {
        $dir = sys_get_temp_dir() . '/fine-n1-' . uniqid();
        mkdir($dir, 0700, true);
        $fixture = $dir . '/text.txt';
        file_put_contents($fixture, self::BOTH_SPREADS);
        $stub = $dir . '/pdftotext';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($fixture) . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        $captured = new \stdClass();
        $provider = new class($captured) implements MidaProvider {
            public function __construct(private \stdClass $captured) {}

            public function chat(array $messages, array $tools = []): array
            {
                $this->captured->user = $messages[1]['content'] ?? '';

                return ['content' => json_encode(['fields' => [
                    'mutuante_nome' => ['value' => 'Banco Exemplo Atlântico, S.A.', 'confidence' => 1],
                    'cenarios' => [[
                        'tipo_cenario' => ['value' => 'variavel_12m', 'confidence' => 1],
                        'montante_credito' => ['value' => 200000, 'confidence' => 1],
                        'prazo_meses' => ['value' => 360, 'confidence' => 1],
                        'spread' => ['value' => 0.85, 'confidence' => 1],
                        'tan' => ['value' => 3.2, 'confidence' => 1],
                        'indexante' => ['value' => 'Euribor a 12 meses', 'confidence' => 1],
                        'prestacao' => ['value' => 865.02, 'confidence' => 1],
                    ]],
                ]]), 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        try {
            $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

            $this->assertStringContainsString('Spread base: 1,500 %', $captured->user);
            $this->assertStringContainsString('Spread contratado: 0,850 %', $captured->user);
            $mapped = $result['scenarios'][0]['mapped'];
            $this->assertSame('0,85%', $mapped['spread']['value']);
            $this->assertSame('3,2%', $mapped['euribor']['value']);
            $this->assertStringContainsString('spread 0,85%', $mapped['estruturaTaxa']['value']);
        } finally {
            @unlink($stub); @unlink($fixture); @unlink($pdf); @rmdir($dir);
        }
    }
}
