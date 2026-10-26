<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100212 (N5) — as FINEs escrevem as taxas em pontos percentuais («0,050%»,
 * «spread 1,250%», «0,5 p.p.») e o prompt pede o número da percentagem (0.05
 * para 0,05%). Um valor sem «%» abaixo de 0,1 era lido como fração e
 * multiplicado por 100: um spread de 0,05% chegava ao mapa como 5% com
 * confiança 1,0. Agora o número fica como o documento o diz; sem unidade e
 * abaixo de 0,1 é ambíguo (0,05% ou 5%?) e vai para «Rever».
 */
class FineFieldMapperSpreadPercentTest extends TestCase
{
    public static function bankSpreadStrings(): array
    {
        return [
            'três casas, vírgula' => ['0,050%', 0.05],
            'ponto, colado' => ['0.05%', 0.05],
            'ponto, com espaço' => ['0.05 %', 0.05],
            'vírgula, duas casas' => ['1,25%', 1.25],
            'ponto, três casas e espaço' => ['1.250 %', 1.25],
            'com rótulo' => ['spread 1,250%', 1.25],
            'pontos percentuais' => ['0,5 p.p.', 0.5],
            'pontos percentuais pequenos' => ['0,05 p.p.', 0.05],
            'pp sem pontos' => ['0,05 pp', 0.05],
        ];
    }

    #[DataProvider('bankSpreadStrings')]
    public function test_a_bank_spread_string_keeps_its_percent_points(string $input, float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parsePercent($input));
    }

    public function test_a_bare_small_number_is_not_multiplied_by_100(): void
    {
        // O que o modelo devolve (um número JSON, como o prompt pede) para
        // «0,050%»: 0.05 — nunca 5.
        $this->assertSame(0.05, FineFieldMapper::parsePercent(0.05));
        $this->assertSame(0.05, FineFieldMapper::parsePercent('0.05'));
        $this->assertSame(0.75, FineFieldMapper::parsePercent(0.75));
        $this->assertSame(2.955, FineFieldMapper::parsePercent(2.955));
    }

    public static function rateFields(): array
    {
        return [
            'spread' => ['spread', 'spread'],
            'tan, a linha «TAN» do mapa' => ['tan', 'euribor'],
            'taxa do período fixo' => ['taxa_fixa_taxa', null],
        ];
    }

    #[DataProvider('rateFields')]
    public function test_a_bare_value_below_0_1_stays_and_goes_to_review(string $field, ?string $column): void
    {
        $result = (new FineFieldMapper())->normalize([$field => ['value' => 0.05, 'confidence' => 1]]);

        $this->assertSame(0.05, $result['extracted'][$field]['value']);
        $this->assertLessThanOrEqual(0.5, $result['confidence'][$field], 'sem unidade, 0,05 pode ser 0,05% ou 5%: «Rever»');
        if ($column !== null) {
            $this->assertSame('0,05%', $result['mapped'][$column]['value']);
            $this->assertLessThanOrEqual(0.5, $result['mapped'][$column]['confidence']);
        }
    }

    #[DataProvider('rateFields')]
    public function test_a_small_value_with_its_unit_is_not_ambiguous(string $field, ?string $column): void
    {
        $result = (new FineFieldMapper())->normalize([$field => ['value' => '0,050%', 'confidence' => 1]]);

        $this->assertSame(0.05, $result['extracted'][$field]['value']);
        $this->assertFalse(FineFieldMapper::isAmbiguousPercent('0,050%', 0.05));
        if ($field === 'spread') {
            $this->assertSame(1.0, $result['confidence'][$field]);
        } else {
            // LF-100212: não é ambíguo, mas uma TAN/taxa fixa de 0,05% está
            // fora do intervalo plausível — vai para «Rever» por ISSO, com motivo.
            $this->assertNotEmpty($result['scenarios'][0]['review'][$field]);
            $this->assertStringContainsString('fora do habitual', $result['scenarios'][0]['review'][$field][0]);
        }
    }

    public function test_real_dev_values_keep_their_confidence(): void
    {
        // Os valores que o DEV tem (26/10): spreads 0,5–1,99 e TAN 2,25–4,55,
        // todos números JSON sem «%».
        $result = (new FineFieldMapper())->normalize([
            'spread' => ['value' => 0.5, 'confidence' => 1],
            'tan' => ['value' => 2.35, 'confidence' => 0.9],
        ]);

        $this->assertSame(0.5, $result['extracted']['spread']['value']);
        $this->assertSame(1.0, $result['confidence']['spread']);
        $this->assertSame(2.35, $result['extracted']['tan']['value']);
        $this->assertSame(0.9, $result['confidence']['tan']);
        $this->assertSame('0,5%', $result['mapped']['spread']['value']);
    }

    public function test_zero_is_not_ambiguous(): void
    {
        $result = (new FineFieldMapper())->normalize(['spread' => ['value' => 0, 'confidence' => 1]]);

        $this->assertSame(0.0, $result['extracted']['spread']['value']);
        $this->assertSame(1.0, $result['confidence']['spread']);
    }
}
