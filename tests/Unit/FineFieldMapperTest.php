<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use PHPUnit\Framework\TestCase;

class FineFieldMapperTest extends TestCase
{
    private FineFieldMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new FineFieldMapper();
    }

    /** @dataProvider moneyProvider */
    public function test_parses_money(string|int|float $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseNumber($input));
    }

    public static function moneyProvider(): array
    {
        return [
            'euro formatted with symbol' => ['150.000,00 €', 150000.00],
            'euro thousands + decimals' => ['150.000,00', 150000.00],
            'plain dot decimal' => ['150000.00', 150000.00],
            'comma decimal only' => ['1234,56', 1234.56],
            'integer' => [150000, 150000.0],
            'non-breaking space' => ["1 234,56\u{00A0}€", 1234.56],
            'empty' => ['', null],
        ];
    }

    /** @dataProvider percentProvider */
    public function test_parses_percent(string $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parsePercent($input));
    }

    public static function percentProvider(): array
    {
        return [
            'percent with comma' => ['1,5%', 1.5],
            'percent with dot' => ['1.5%', 1.5],
            'bare fraction becomes percent' => ['0,015', 1.5],
            'whole percent no sign' => ['2', 2.0],
            'spread three decimals' => ['0,500%', 0.5],
        ];
    }

    /** @dataProvider monthsProvider */
    public function test_parses_months(string $input, ?int $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseMonths($input));
    }

    public static function monthsProvider(): array
    {
        return [
            'bare months' => ['360', 360],
            'explicit months' => ['360 meses', 360],
            'years converted' => ['30 anos', 360],
            'single year' => ['1 ano', 12],
        ];
    }

    public function test_formats_money_like_editor(): void
    {
        // Mirrors simFmtMoney: no thousands separator, comma decimal, € suffix.
        $this->assertSame('150000,00€', FineFieldMapper::formatMoneyPt(150000));
        $this->assertSame('1234,56€', FineFieldMapper::formatMoneyPt(1234.559));
    }

    public function test_formats_percent_trimming_zeros(): void
    {
        $this->assertSame('1,5%', FineFieldMapper::formatPercentPt(1.5));
        $this->assertSame('1%', FineFieldMapper::formatPercentPt(1.0));
        $this->assertSame('0,5%', FineFieldMapper::formatPercentPt(0.5));
    }

    public function test_formats_years_from_months(): void
    {
        $this->assertSame('30', FineFieldMapper::formatYears(360));
        $this->assertSame('25,5', FineFieldMapper::formatYears(306));
    }

    public function test_normalize_maps_fine_fields_onto_map_columns(): void
    {
        $modelFields = [
            'valor_imovel' => ['value' => '200000', 'confidence' => 0.95],
            'montante_credito' => ['value' => '160.000,00', 'confidence' => 0.9],
            'prestacao' => ['value' => '650,00', 'confidence' => 0.8],
            'prazo_meses' => ['value' => '360', 'confidence' => 0.99],
            'spread' => ['value' => '1,0', 'confidence' => 0.85],
            'tan' => ['value' => '3,5', 'confidence' => 0.6],
            'seguro_vida' => ['value' => '25,00', 'confidence' => 0.4],
        ];

        $result = $this->mapper->normalize($modelFields);
        $mapped = $result['mapped'];

        // Correct map columns, PT-formatted, matching the editor's own style.
        $this->assertSame('200000,00€', $mapped['valorAquisicao']['value']);
        $this->assertSame('160000,00€', $mapped['valorEmprestimo']['value']);
        $this->assertSame('650,00€', $mapped['prestacao']['value']);
        $this->assertSame('30', $mapped['duracao']['value']);
        $this->assertSame('1%', $mapped['spread']['value']);
        // "tan" feeds the map's TAN column, whose editor key is "euribor".
        $this->assertSame('3,5%', $mapped['euribor']['value']);
        $this->assertSame('25,00€', $mapped['seguroVida']['value']);

        // Confidence is carried through per mapped column.
        $this->assertSame(0.95, $mapped['valorAquisicao']['confidence']);
        $this->assertSame(0.4, $mapped['seguroVida']['confidence']);
        $this->assertSame('valor_imovel', $mapped['valorAquisicao']['source']);
    }

    public function test_normalize_skips_missing_and_empty_fields(): void
    {
        $result = $this->mapper->normalize([
            'montante_credito' => ['value' => '100000', 'confidence' => 0.9],
            'valor_imovel' => ['value' => null, 'confidence' => 0.0],
        ]);

        $this->assertArrayHasKey('valorEmprestimo', $result['mapped']);
        $this->assertArrayNotHasKey('valorAquisicao', $result['mapped']);
        $this->assertArrayNotHasKey('spread', $result['mapped']);
        // Extracted always carries every canonical field (null when absent).
        $this->assertNull($result['extracted']['valor_imovel']['value']);
    }

    public function test_normalize_accepts_bare_scalar_without_confidence_wrapper(): void
    {
        $result = $this->mapper->normalize([
            'montante_credito' => '150000',
        ]);

        $this->assertSame('150000,00€', $result['mapped']['valorEmprestimo']['value']);
        $this->assertNull($result['mapped']['valorEmprestimo']['confidence']);
    }
}
