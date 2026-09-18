<?php

namespace Tests\Unit;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100211 (N2) — stress test de 10/09: o prompt mandava o modelo somar o IMT
 * e os Impostos do Selo; o total variava 0,1–0,9 % entre execuções em 3 das 8
 * FINEs reais e em 6 delas nem aparecia no PDF. O modelo devolve as parcelas e
 * a soma é feita no PHP.
 */
class FineTaxParcelsTest extends TestCase
{
    public function test_the_parcels_are_summed_in_php_to_the_cent(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => null, 'confidence' => 0.9, 'parcelas' => [3542.02, '1.600,00', '1080']],
        ]);

        $this->assertSame(6222.02, $result['extracted']['impostos_escritura']['value']);
        $this->assertSame([3542.02, '1.600,00', '1080'], $result['extracted']['impostos_escritura']['parcelas']);
        $this->assertSame('6222,02€', $result['mapped']['impostosEscritura']['value']);
        $this->assertSame(0.9, $result['confidence']['impostos_escritura']);
    }

    /**
     * Revisão L-14: um total que o documento indica e que não bate com a soma
     * das parcelas fica (era substituído pela soma); a diferença vai para rever.
     */
    public function test_a_document_total_that_disagrees_with_the_parcels_is_kept_and_flagged(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => 6180.5, 'confidence' => 1, 'parcelas' => [3542.02, 1600, 1080]],
        ]);

        $this->assertSame(6180.5, $result['extracted']['impostos_escritura']['value']);
        $this->assertLessThan(0.7, $result['confidence']['impostos_escritura'], 'um total que não bate com as parcelas vai para revisão');
    }

    /** Revisão L-14: parcelas como objetos ({descricao, valor}) somam-se. */
    public function test_parcels_sent_as_objects_are_summed(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => null, 'confidence' => 0.9, 'parcelas' => [
                ['descricao' => 'IMT', 'valor' => 3542.02],
                ['descricao' => 'Imposto do Selo (aquisição)', 'valor' => '1.600,00'],
                ['descricao' => 'Imposto do Selo (crédito)', 'valor' => 1080],
            ]],
        ]);

        $this->assertSame(6222.02, $result['extracted']['impostos_escritura']['value']);
        $this->assertSame(0.9, $result['confidence']['impostos_escritura']);
        $this->assertSame([3542.02, '1.600,00', 1080], $result['extracted']['impostos_escritura']['parcelas']);
    }

    public function test_a_matching_document_total_keeps_its_confidence(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => 6222.02, 'confidence' => 1, 'parcelas' => [3542.02, 1600, 1080]],
        ]);

        $this->assertSame(6222.02, $result['extracted']['impostos_escritura']['value']);
        $this->assertSame(1.0, $result['confidence']['impostos_escritura']);
    }

    public function test_an_unreadable_parcel_keeps_the_model_total_for_review(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => 6222.02, 'confidence' => 1, 'parcelas' => [3542.02, '1600 + 1080']],
        ]);

        $this->assertSame(6222.02, $result['extracted']['impostos_escritura']['value']);
        $this->assertLessThan(0.7, $result['confidence']['impostos_escritura']);
    }

    /** Revisão L-13: «[3542.02, "0,8%"]» não é 3542,82€. */
    public function test_a_parcel_given_as_a_rate_is_never_summed_as_euros(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => null, 'confidence' => 1, 'parcelas' => [3542.02, '0,8%']],
        ]);

        $this->assertNull($result['extracted']['impostos_escritura']['value']);
        $this->assertLessThanOrEqual(0.5, $result['confidence']['impostos_escritura']);
        $this->assertArrayNotHasKey('impostosEscritura', $result['mapped']);
        $this->assertNull(FineFieldMapper::sumParcels([3542.02, '0,8 %']));
    }

    public function test_without_parcels_nothing_changes(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => 6222.02, 'confidence' => 1],
        ]);

        $this->assertSame(6222.02, $result['extracted']['impostos_escritura']['value']);
        $this->assertArrayNotHasKey('parcelas', $result['extracted']['impostos_escritura']);
    }

    /**
     * LF-100232 — the DPA (despesas_escritura) is a sum of bank-specific parts
     * (UCI: solicitadoria + Casa Pronta). Same rule as the taxes: the model
     * returns the parts, PHP sums them, and the map's DPA cell gets the total.
     */
    public function test_the_dpa_parts_are_summed_in_php_and_fill_the_dpa_cell(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'despesas_escritura' => ['value' => null, 'confidence' => 0.9, 'parcelas' => [450, '375,50']],
        ]);

        $this->assertSame(825.5, $result['extracted']['despesas_escritura']['value']);
        $this->assertSame([450, '375,50'], $result['extracted']['despesas_escritura']['parcelas']);
        $this->assertSame('825,50€', $result['mapped']['custosOperacao']['value']);
        $this->assertSame(0.9, $result['confidence']['despesas_escritura']);
    }

    public function test_a_dpa_total_that_disagrees_with_its_parts_is_kept_and_flagged(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'despesas_escritura' => ['value' => 900, 'confidence' => 1, 'parcelas' => [450, 375.5]],
        ]);

        $this->assertSame(900.0, (float) $result['extracted']['despesas_escritura']['value']);
        $this->assertSame(0.5, $result['confidence']['despesas_escritura']);
    }

    /**
     * LF-100232 — once the DPA and the taxes asked for parts, the model returned
     * the bank's commissions as parts too (value null). Unsummed, a real
     * Santander FINE left Custos Contratuais empty in 3 of 3 runs.
     */
    public function test_the_commission_parts_are_summed_into_custos_contratuais(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'comissoes_iniciais' => ['value' => null, 'confidence' => 1, 'parcelas' => [239.2, '754,00']],
        ]);

        $this->assertSame(993.2, $result['extracted']['comissoes_iniciais']['value']);
        $this->assertSame('993,20€', $result['mapped']['outrasObrigacoes']['value']);
        $this->assertSame(1.0, (float) $result['confidence']['comissoes_iniciais']);
    }

    public function test_the_prompt_asks_for_parcels_not_a_sum(): void
    {
        $provider = new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array
            {
                return [];
            }

            public function name(): string
            {
                return 'none';
            }
        };
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))
            ->invoke(new FineExtractionService($provider, new FineFieldMapper()));

        $this->assertStringContainsString('"parcelas"', $prompt);
        $this->assertStringContainsString('NÃO somes tu', $prompt);
        $this->assertStringNotContainsString('faz tu a soma', $prompt);
    }
}
