<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100211 (O2) — números errados em silêncio. As sondas offline de 10/09
 * mostraram que `parseNumber` tirava tudo o que não era dígito e colava o resto:
 * "30 anos (360 meses)" → 30360 meses, "3542.02 + 2000" → 3542.022, "200.000"
 * → 200 €, "200,000.00" → 200 €, "1.010" → 1,01 €. Um valor que não é
 * exatamente UM número passa a null (e é assinalado para revisão), e os que o
 * são leem-se bem.
 */
class FineFieldMapperParsingTest extends TestCase
{
    public static function moneyStrings(): array
    {
        return [
            'dot-only PT thousands' => ['200.000', 200000.0],
            'dot-only PT thousands, small' => ['1.010', 1010.0],
            'PT thousands + decimals + €' => ['200.000,00 €', 200000.0],
            'EN thousands + decimals' => ['200,000.00', 200000.0],
            'PT with several groups' => ['1.234.567,89', 1234567.89],
            'space-grouped thousands' => ['350 000 €', 350000.0],
            'EUR prefix, space-grouped' => ['EUR 200 000,00', 200000.0],
            'PT decimal' => ['836,53', 836.53],
            'plain decimal' => ['6742.02', 6742.02],
            'JSON number' => [150000, 150000.0],
            'two numbers: a sum' => ['3542.02 + 2000', null],
            'two numbers: a term' => ['30 anos (360 meses)', null],
            'ambiguous comma group' => ['200,000', null],
            'no number' => ['n/d', null],
        ];
    }

    #[DataProvider('moneyStrings')]
    public function test_money_strings_are_read_or_refused_never_glued(string|int $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseMoney($input));
    }

    public static function genericNumbers(): array
    {
        return [
            // Fora do dinheiro um ponto sozinho continua decimal (2.955%).
            'dot decimal' => ['2.955', 2.955],
            'EN thousands + decimals' => ['1,234.56', 1234.56],
            'two numbers' => ['30 anos (360 meses)', null],
            'sum' => ['3542.02 + 2000', null],
            'nbsp thousands' => ["1\u{00A0}234,56 €", 1234.56],
        ];
    }

    #[DataProvider('genericNumbers')]
    public function test_parse_number_never_concatenates_digits(string $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseNumber($input));
    }

    public static function percentStrings(): array
    {
        return [
            'comma + sign' => ['2,955 %', 2.955],
            'dot, no sign' => ['2.955', 2.955],
            'comma, no sign' => ['0,85', 0.85],
            'small with sign' => ['0,05 %', 0.05],
            'two rates' => ['2,8% depois 0,75%', null],
        ];
    }

    #[DataProvider('percentStrings')]
    public function test_percent_strings(string $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parsePercent($input));
    }

    public static function termStrings(): array
    {
        return [
            'years then months' => ['30 anos (360 meses)', 360],
            'months then years' => ['360 meses (30 anos)', 360],
            'disagreeing units' => ['30 anos (300 meses)', null],
            'years only' => ['30 anos', 360],
            'months only' => ['360 meses', 360],
            'one month' => ['1 mês', 1],
            'bare number' => ['360', 360],
            'two bare numbers' => ['24 ou 36', null],
        ];
    }

    #[DataProvider('termStrings')]
    public function test_terms_in_months(string $input, ?int $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseMonths($input));
    }

    /** Revisão L-8: sinais e prazos não positivos. */
    public function test_signs_and_non_positive_terms(): void
    {
        $this->assertSame(-150.0, FineFieldMapper::parseNumber("\u{2212}150"));
        $this->assertSame(-5.0, FineFieldMapper::parseNumber('- 5'));
        $this->assertNull(FineFieldMapper::parseNumber('3542.02 - 2000'));
        $this->assertNull(FineFieldMapper::parseMonths('-12'));
        $this->assertNull(FineFieldMapper::parseMonths('0'));
        $this->assertNull(FineFieldMapper::parseMonths(0));
        $this->assertNull(FineFieldMapper::parseMonths('-2 anos'));
        $this->assertNull(FineFieldMapper::parseMonths('0 meses'));
        $this->assertSame(360, FineFieldMapper::parseMonths('360'));
    }

    public function test_a_term_said_twice_reaches_the_map_as_30_years_not_30360_months(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'prazo_meses' => ['value' => '30 anos (360 meses)', 'confidence' => 1],
            'montante_credito' => ['value' => '200.000', 'confidence' => 1],
        ]);

        $this->assertSame(360, $result['extracted']['prazo_meses']['value']);
        $this->assertSame('30', $result['mapped']['duracao']['value']);
        $this->assertSame('200000,00€', $result['mapped']['valorEmprestimo']['value']);
    }

    public function test_an_unreadable_value_is_dropped_with_zero_confidence(): void
    {
        $result = (new FineFieldMapper())->normalize([
            'impostos_escritura' => ['value' => '3542.02 + 2000', 'confidence' => 1],
        ]);

        $this->assertNull($result['extracted']['impostos_escritura']['value']);
        $this->assertSame('3542.02 + 2000', $result['extracted']['impostos_escritura']['raw']);
        $this->assertSame(0.0, $result['confidence']['impostos_escritura']);
        $this->assertArrayNotHasKey('impostosEscritura', $result['mapped']);
    }

    public function test_the_basis_must_be_exactly_annual_to_be_divided(): void
    {
        $mapper = new FineFieldMapper();

        $annual = $mapper->normalize(['seguro_multirriscos' => ['value' => 354.14, 'confidence' => 0.9, 'basis' => 'anual']]);
        $this->assertSame(29.51, $annual['extracted']['seguro_multirriscos']['value']);

        // Já convertido pelo modelo: não se divide outra vez; fica para rever.
        $described = $mapper->normalize(['seguro_multirriscos' => ['value' => 29.51, 'confidence' => 0.9, 'basis' => 'anual (convertido para mensal)']]);
        $this->assertSame(29.51, $described['extracted']['seguro_multirriscos']['value']);
        $this->assertLessThan(0.7, $described['confidence']['seguro_multirriscos']);

        $monthly = $mapper->normalize(['seguro_multirriscos' => ['value' => 29.51, 'confidence' => 0.9, 'basis' => 'mensal']]);
        $this->assertSame(29.51, $monthly['extracted']['seguro_multirriscos']['value']);
        $this->assertSame(0.9, $monthly['confidence']['seguro_multirriscos']);
    }
}
