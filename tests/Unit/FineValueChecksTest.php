<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use App\Services\Fine\FineValueChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100212 — o «Rever» da revisão da FINE confiava só na confiança que o
 * modelo declara (quase sempre 1,0). Agora o servidor também confere os
 * valores: intervalos plausíveis por campo, a prestação contra a anuidade de
 * montante/taxa/prazo, a TAN contra indexante + spread e o montante contra o
 * pedido no processo. Cada verificação baixa a confiança do campo para 0,5 e
 * deixa o motivo em pt-PT na célula do mapa (`review`).
 */
class FineValueChecksTest extends TestCase
{
    /**
     * Uma FINE coerente como as do DEV: 200 000 € a 30 anos, mista 24 meses a
     * 2,85 %, depois Euribor + 0,7 %; a prestação é a anuidade a 2,85 %.
     */
    private static function consistentScenario(array $override = []): array
    {
        $scenario = [
            'tipo_cenario' => ['value' => 'mista', 'confidence' => 1],
            'montante_credito' => ['value' => 200000, 'confidence' => 1],
            'prazo_meses' => ['value' => 360, 'confidence' => 1],
            'taxa_fixa_meses' => ['value' => 24, 'confidence' => 1],
            'taxa_fixa_taxa' => ['value' => 2.85, 'confidence' => 1],
            'tan' => ['value' => 2.85, 'confidence' => 1],
            'spread' => ['value' => 0.7, 'confidence' => 1],
            'indexante' => ['value' => 'Euribor a 6 meses', 'confidence' => 1],
            'prestacao' => ['value' => 827.11, 'confidence' => 1],
        ];

        return array_replace($scenario, $override);
    }

    private static function normalize(array $scenario, array $process = []): array
    {
        return (new FineFieldMapper())->normalize(['cenarios' => [$scenario]], $process);
    }

    public function test_a_consistent_real_looking_fine_raises_nothing(): void
    {
        $this->assertEqualsWithDelta(827.11, FineValueChecks::annuity(200000, 2.85, 360), 0.01);

        $result = self::normalize(self::consistentScenario(), ['loan_amount' => 210000]);

        $this->assertSame([], $result['scenarios'][0]['review']);
        foreach ($result['mapped'] as $column => $cell) {
            $this->assertArrayNotHasKey('review', $cell, $column);
        }
        $this->assertSame(1.0, $result['confidence']['prestacao']);
        $this->assertSame(1.0, $result['confidence']['tan']);
        $this->assertSame(1.0, $result['confidence']['montante_credito']);
    }

    public function test_an_instalment_that_does_not_match_the_annuity_goes_to_review(): void
    {
        // CGD no DEV: 118,75 € é a prestação de carência (só juros) de 50 000 €.
        $result = self::normalize(self::consistentScenario([
            'montante_credito' => ['value' => 50000, 'confidence' => 1],
            'prestacao' => ['value' => 118.75, 'confidence' => 1],
        ]));

        $cell = $result['mapped']['prestacao'];
        $this->assertSame(0.5, $cell['confidence']);
        $this->assertCount(1, $cell['review']);
        $this->assertStringStartsWith('Prestação não bate certo com montante, TAN e prazo', $cell['review'][0]);
        $this->assertStringContainsString('206,78€', $cell['review'][0]);
        // Só a prestação: o resto continua com a confiança do modelo.
        $this->assertSame(1.0, $result['confidence']['montante_credito']);
        $this->assertArrayNotHasKey('review', $result['mapped']['valorEmprestimo']);
    }

    public function test_either_stated_rate_may_explain_the_instalment(): void
    {
        // A FINE dá a TAN da parte variável e a prestação inicial é a da taxa
        // fixa: bate com uma das duas, não é incoerente.
        $result = self::normalize(self::consistentScenario(['tan' => ['value' => 3.413, 'confidence' => 1]]));

        $this->assertArrayNotHasKey('review', $result['mapped']['prestacao']);
    }

    public function test_tan_minus_spread_outside_any_euribor_goes_to_review(): void
    {
        // TAN e spread trocados: 0,7 − 2,85 dá um indexante de -2,15 %.
        $result = self::normalize(self::consistentScenario([
            'tan' => ['value' => 0.7, 'confidence' => 1],
            'spread' => ['value' => 2.85, 'confidence' => 1],
            'taxa_fixa_taxa' => ['value' => null, 'confidence' => 0],
            'taxa_fixa_meses' => ['value' => null, 'confidence' => 0],
            'prestacao' => ['value' => FineValueChecks::annuity(200000, 0.7, 360), 'confidence' => 1],
        ]));

        foreach (['euribor', 'spread'] as $column) {
            $cell = $result['mapped'][$column];
            $this->assertSame(0.5, $cell['confidence'], $column);
            $this->assertStringStartsWith('TAN não bate certo com indexante + spread', $cell['review'][0], $column);
        }
    }

    public function test_a_fixed_rate_for_the_whole_term_has_no_index_to_check(): void
    {
        $result = self::normalize(self::consistentScenario([
            'taxa_fixa_meses' => ['value' => 360, 'confidence' => 1],
            'spread' => ['value' => 3.0, 'confidence' => 1],
        ]));

        $this->assertArrayNotHasKey('review', $result['mapped']['euribor']);
    }

    public function test_an_amount_far_from_the_process_request_goes_to_review(): void
    {
        $result = self::normalize(self::consistentScenario(), ['loan_amount' => 90000]);

        $cell = $result['mapped']['valorEmprestimo'];
        $this->assertSame(0.5, $cell['confidence']);
        $this->assertSame(['Montante diferente do pedido no processo (90000,00€)'], $cell['review']);

        // Sem pedido no processo (ou 0), nada a comparar.
        $this->assertArrayNotHasKey('review', self::normalize(self::consistentScenario(), ['loan_amount' => 0])['mapped']['valorEmprestimo']);
        $this->assertArrayNotHasKey('review', self::normalize(self::consistentScenario())['mapped']['valorEmprestimo']);
    }

    public static function outOfRange(): array
    {
        return [
            'spread lido como a TAN' => ['spread', 4.5, 'spread', 'Spread fora do habitual (0% a 4%)'],
            'TAN lida como o LTV' => ['tan', 80, 'euribor', 'TAN fora do habitual (0,3% a 8,5%)'],
            'prazo em anos' => ['prazo_meses', 30, 'duracao', 'Prazo fora do habitual (60 meses a 480 meses)'],
            'prazo acima de 40 anos' => ['prazo_meses', 600, 'duracao', 'Prazo fora do habitual (60 meses a 480 meses)'],
            'montante em milhares' => ['montante_credito', 200, 'valorEmprestimo', 'Montante fora do habitual (10.000 € a 5.000.000 €)'],
            'prestação anual' => ['prestacao', 25000, 'prestacao', 'Prestação fora do habitual (50 € a 20.000 €)'],
        ];
    }

    #[DataProvider('outOfRange')]
    public function test_a_value_outside_its_plausible_range_goes_to_review(string $field, float $value, string $column, string $reason): void
    {
        $result = self::normalize(self::consistentScenario([$field => ['value' => $value, 'confidence' => 1]]));

        $cell = $result['mapped'][$column];
        $this->assertSame(0.5, $cell['confidence']);
        $this->assertContains($reason, $cell['review']);
    }

    public function test_a_fixed_rate_out_of_range_flags_the_rate_structure(): void
    {
        $result = self::normalize(self::consistentScenario(['taxa_fixa_taxa' => ['value' => 28.5, 'confidence' => 1]]));

        $this->assertSame(['Taxa fixa fora do habitual (0,3% a 8,5%)'], $result['mapped']['estruturaTaxa']['review']);
        $this->assertSame(0.5, $result['confidence']['taxa_fixa_taxa']);
    }

    public function test_the_model_confidence_rule_is_unchanged(): void
    {
        // Uma confiança baixa do modelo continua a ser a dele (não sobe nem
        // ganha motivo); uma verificação nunca a sobe.
        $result = self::normalize(self::consistentScenario(['spread' => ['value' => 0.7, 'confidence' => 0.3]]));
        $this->assertSame(0.3, $result['mapped']['spread']['confidence']);
        $this->assertArrayNotHasKey('review', $result['mapped']['spread']);

        $low = self::normalize(self::consistentScenario(['prestacao' => ['value' => 118.75, 'confidence' => 0.2]]));
        $this->assertSame(0.2, $low['mapped']['prestacao']['confidence']);
    }

    public function test_the_ranges_live_in_config_not_in_the_code(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/fine_checks.php';
        $this->assertSame($config, FineValueChecks::defaults());
        $this->assertSame([0.0, 4.0], $config['ranges']['spread']);

        // Outro intervalo na configuração muda o resultado.
        $config['ranges']['spread'] = [0.0, 0.5];
        $reasons = (new FineValueChecks($config))->reasons((new FineFieldMapper())->normalize(['cenarios' => [self::consistentScenario()]])['scenarios'][0]['extracted']);
        $this->assertSame(['Spread fora do habitual (0% a 0,5%)'], $reasons['spread']);
    }
}
