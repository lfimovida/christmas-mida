<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use PHPUnit\Framework\TestCase;

/**
 * Revisão P-1 — as FINEs usam o traço como separador entre o rótulo e o valor
 * («Montante – 200.000,00 €»). Desde a L-8 um traço antes de um algarismo era
 * lido como sinal: -200 000 € no mapa, spread negativo e uma parcela de imposto
 * subtraída, tudo com confiança 1. Nenhum montante nem taxa de uma FINE é
 * negativo. (Com o modelo real o traço não chegou ao parser — rede de segurança.)
 */
class FineDashSeparatorTest extends TestCase
{
    public function test_a_dash_between_a_label_and_the_value_is_a_separator(): void
    {
        $this->assertSame(0.85, FineFieldMapper::parsePercent('Spread – 0,85 %'));
        $this->assertSame(200000.0, FineFieldMapper::parseMoney('Montante - 200.000,00 €'));
        $this->assertSame(951.59, FineFieldMapper::parseMoney('Prestação – 951,59 €'));
    }

    public function test_a_negative_money_or_rate_never_reaches_the_map(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'montante_credito' => ['value' => '– 200.000,00 €', 'confidence' => 1],
            'comissoes_iniciais' => ['value' => '- 1.200,00 €', 'confidence' => 1],
            'spread' => ['value' => '-0,85 %', 'confidence' => 1],
            'prestacao' => ['value' => 'Prestação – 951,59 €', 'confidence' => 1],
        ]);

        foreach (['montante_credito' => 'valorEmprestimo', 'comissoes_iniciais' => 'outrasObrigacoes', 'spread' => 'spread'] as $field => $column) {
            $this->assertNull($result['extracted'][$field]['value'], $field);
            $this->assertSame(0.0, $result['confidence'][$field], $field);
            $this->assertArrayNotHasKey($column, $result['mapped'], $field);
        }
        $this->assertSame('951,59€', $result['mapped']['prestacao']['value']);
        $this->assertSame(1.0, $result['confidence']['prestacao']);
    }

    public function test_a_negative_tax_parcel_is_never_subtracted(): void
    {
        $this->assertNull(FineFieldMapper::sumParcels([3542.02, '- 1.200,00 €']));

        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => null, 'confidence' => 1, 'parcelas' => [3542.02, '– 1.600,00 €']],
        ]);
        $this->assertNull($result['extracted']['impostos_escritura']['value']);
        $this->assertLessThanOrEqual(0.5, $result['confidence']['impostos_escritura']);
        $this->assertArrayNotHasKey('impostosEscritura', $result['mapped']);
    }
}
