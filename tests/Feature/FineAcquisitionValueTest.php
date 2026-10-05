<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use Tests\TestCase;

/**
 * LF-100451 — numa FINE com «Valor de aquisição» (90 000) e «Valor estimado de
 * avaliação» (155 000) o Mapa tem de receber o primeiro. A escolha é do modelo,
 * por isso o que se prova aqui é o contrato: o pedido ao modelo separa os dois
 * campos, `valorAquisicao` vem sempre de `valor_imovel`, e a avaliação nunca
 * chega à coluna do mapa.
 */
class FineAcquisitionValueTest extends TestCase
{
    /** Uma oferta mínima, para a extração não ser recusada como «não é uma FINE». */
    private function offer(): array
    {
        return ['cenarios' => [['prestacao' => ['value' => 500, 'confidence' => 0.9]]]];
    }

    private function run_extraction(array $fields): array
    {
        $captured = new \stdClass();
        $provider = new class($captured, json_encode(['fields' => $fields])) implements MidaProvider {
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

                return ['content' => $this->content, 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        $dir = sys_get_temp_dir() . '/fine_acq_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/text.txt', 'Valor de aquisição 90.000,00 EUR; Valor estimado de avaliação 155.000,00 EUR');
        $stub = $dir . '/pdftotext.sh';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($dir . '/text.txt') . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        file_put_contents($dir . '/in.pdf', '%PDF-1.4 dummy');

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($dir . '/in.pdf');
        $result['system'] = $captured->system;

        return $result;
    }

    public function test_the_prompt_asks_for_the_purchase_price_and_keeps_the_appraisal_apart(): void
    {
        $r = $this->run_extraction(['cenarios' => [['prestacao' => ['value' => 500, 'confidence' => 0.9]]]]);

        // Âncora positiva: os dois campos existem na estrutura e nas definições.
        $this->assertStringContainsString('"valor_imovel"', $r['system']);
        $this->assertStringContainsString('"valor_avaliacao"', $r['system']);
        $this->assertMatchesRegularExpression('/- valor_imovel: o PREÇO de aquisição/u', $r['system']);
        $this->assertStringContainsString('NUNCA o valor de avaliação', $r['system']);
        $this->assertMatchesRegularExpression('/- valor_avaliacao: .*avaliação/u', $r['system']);
    }

    public function test_acquisition_and_appraisal_differ_the_map_gets_the_acquisition(): void
    {
        $r = $this->run_extraction([
            'valor_imovel' => ['value' => 90000, 'confidence' => 0.95],
            'valor_avaliacao' => ['value' => 155000, 'confidence' => 0.95],
            'cenarios' => [['prestacao' => ['value' => 500, 'confidence' => 0.9]]],
        ]);

        $this->assertSame('90000,00€', $r['mapped']['valorAquisicao']['value']);
        // A avaliação é guardada na extração, mas não vira coluna do mapa.
        $this->assertEquals(155000, $r['extracted']['valor_avaliacao']['value']);
        foreach ($r['mapped'] as $key => $info) {
            $this->assertNotSame('155000,00€', $info['value'], "{$key} não pode levar a avaliação");
        }
    }

    public function test_both_values_equal_and_only_one_present(): void
    {
        $equal = $this->run_extraction([
            'valor_imovel' => ['value' => 120000, 'confidence' => 0.9],
            'valor_avaliacao' => ['value' => 120000, 'confidence' => 0.9],
        ] + $this->offer());
        $this->assertSame('120000,00€', $equal['mapped']['valorAquisicao']['value']);

        $onlyPrice = $this->run_extraction(['valor_imovel' => ['value' => 90000, 'confidence' => 0.9]] + $this->offer());
        $this->assertSame('90000,00€', $onlyPrice['mapped']['valorAquisicao']['value']);

        // Só avaliação (sem preço): nada é inventado para o mapa.
        $onlyAppraisal = $this->run_extraction(['valor_avaliacao' => ['value' => 155000, 'confidence' => 0.9]] + $this->offer());
        $this->assertArrayNotHasKey('valorAquisicao', $onlyAppraisal['mapped']);
    }

    public function test_the_mapper_contract_is_valor_imovel_only(): void
    {
        $this->assertSame(['valor_imovel', 'money'], FineFieldMapper::DOCUMENT_MAP_COLUMNS['valorAquisicao']);
        $this->assertArrayHasKey('valor_avaliacao', FineFieldMapper::DOCUMENT_FIELDS);
        foreach (FineFieldMapper::MAP_COLUMNS as $col => [$source]) {
            $this->assertNotSame('valor_avaliacao', $source, "{$col} não pode ler a avaliação");
        }
    }
}
