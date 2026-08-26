<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use Tests\TestCase;

/**
 * The FINE extraction after the 20/08 meeting:
 *  - LF-343: one block per offer scenario described in the FINE;
 *  - D1/R1: only the selective field set;
 *  - D2/L1: no projected future variable-rate instalment — spread + structure;
 *  - Excel row 340: the FINE's own seguro de vida is never used.
 *
 * The AI call is faked, so this asserts our contract with the model (the
 * instructions we send) and our handling of what comes back.
 */
class FineScenarioExtractionTest extends TestCase
{
    /** @return array{0: MidaProvider, 1: \stdClass} */
    private function fakeProvider(string $content): array
    {
        $captured = new \stdClass();
        $captured->system = null;

        $provider = new class($captured, $content) implements MidaProvider {
            public function __construct(private \stdClass $captured, private string $content)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                foreach ($messages as $m) {
                    if (($m['role'] ?? null) === 'system') {
                        $this->captured->system = $m['content'];
                    }
                }

                return [
                    'content' => $this->content,
                    'tool_calls' => [],
                    'finish_reason' => 'stop',
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                ];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        return [$provider, $captured];
    }

    /** A readable dummy PDF plus a pdftotext stub that emits fixed text. */
    private function stubPdf(string $text = 'Secção 1 Mutuante — texto da FINE'): string
    {
        $dir = sys_get_temp_dir() . '/fine_scen_' . uniqid();
        mkdir($dir);

        $fixture = $dir . '/text.txt';
        file_put_contents($fixture, $text);

        $stub = $dir . '/pdftotext.sh';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($fixture) . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);

        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        return $pdf;
    }

    public function test_a_multi_scenario_fine_produces_one_block_per_scenario(): void
    {
        $json = json_encode(['fields' => [
            'mutuante_nome' => ['value' => 'Banco BPI', 'confidence' => 0.99],
            'valor_imovel' => ['value' => 200000, 'confidence' => 0.9],
            'cenarios' => [
                [
                    'tipo_cenario' => ['value' => 'variavel_12m', 'confidence' => 0.9],
                    'montante_credito' => ['value' => 160000, 'confidence' => 0.95],
                    'prazo_meses' => ['value' => 360, 'confidence' => 0.95],
                    'spread' => ['value' => 0.9, 'confidence' => 0.9],
                    'indexante' => ['value' => 'Euribor a 12 meses', 'confidence' => 0.9],
                    'prestacao' => ['value' => 690.5, 'confidence' => 0.85],
                    'seguro_multirriscos' => ['value' => 354.14, 'confidence' => 0.8, 'basis' => 'anual'],
                ],
                [
                    'tipo_cenario' => ['value' => 'fixa', 'confidence' => 0.9],
                    'taxa_fixa_taxa' => ['value' => 3.4, 'confidence' => 0.9],
                    'prestacao' => ['value' => 720.0, 'confidence' => 0.85],
                ],
            ],
        ]]);

        [$provider, $captured] = $this->fakeProvider($json);
        $result = (new FineExtractionService($provider, new FineFieldMapper()))
            ->extractFromPdf($this->stubPdf());

        $this->assertCount(2, $result['scenarios']);
        $this->assertSame(['variavel_12m', 'fixa'], array_column($result['scenarios'], 'type'));

        // Insurance normalized to monthly, escritura/spread mapped per scenario.
        $this->assertSame('29,51€', $result['scenarios'][0]['mapped']['multirriscos']['value']);
        $this->assertSame('0,9%', $result['scenarios'][0]['mapped']['spread']['value']);
        // Structure of the rate instead of a projected instalment (D2).
        $this->assertSame(
            'Euribor a 12 meses + spread 0,9%',
            $result['scenarios'][0]['mapped']['estruturaTaxa']['value']
        );

        // The flat prefill (pre-LF-343 contract) is the first scenario.
        $this->assertSame('690,50€', $result['mapped']['prestacao']['value']);

        // The instructions we send carry the two binding rules.
        $this->assertStringContainsString('NUNCA calcules nem apresentes uma prestação FUTURA', $captured->system);
        $this->assertStringContainsString('SEGURO DE VIDA da FINE NÃO é extraído', $captured->system);
    }

    /** Row 340 again, end to end: a model that insists still gets ignored. */
    public function test_a_life_insurance_value_from_the_model_is_dropped(): void
    {
        $json = json_encode(['fields' => [
            'cenarios' => [[
                'tipo_cenario' => ['value' => 'mista', 'confidence' => 0.9],
                'seguro_vida' => ['value' => 31.2, 'confidence' => 1.0],
                'prestacao' => ['value' => 700, 'confidence' => 0.9],
            ]],
        ]]);

        [$provider] = $this->fakeProvider($json);
        $result = (new FineExtractionService($provider, new FineFieldMapper()))
            ->extractFromPdf($this->stubPdf());

        $this->assertArrayNotHasKey('seguroVida', $result['mapped']);
        $this->assertArrayNotHasKey('seguroVida', $result['scenarios'][0]['mapped']);
    }

    /** A single-offer FINE (the pre-LF-343 shape) still works. */
    public function test_a_flat_extraction_becomes_one_untyped_scenario(): void
    {
        $json = json_encode(['fields' => [
            'montante_credito' => ['value' => 100000, 'confidence' => 0.9],
            'prazo_meses' => ['value' => 300, 'confidence' => 0.9],
        ]]);

        [$provider] = $this->fakeProvider($json);
        $result = (new FineExtractionService($provider, new FineFieldMapper()))
            ->extractFromPdf($this->stubPdf());

        $this->assertCount(1, $result['scenarios']);
        $this->assertNull($result['scenarios'][0]['type']);
        $this->assertSame('100000,00€', $result['mapped']['valorEmprestimo']['value']);
        $this->assertSame('25', $result['mapped']['duracao']['value']);
    }
}
