<?php

namespace Tests\Unit;

use App\Support\BankNameMatcher;
use PHPUnit\Framework\TestCase;

/**
 * LF-1092: two FINEs uploaded by the GC never showed up on the client's
 * bank-choice page. The cause is here — a FINE is registered under the bank
 * contact's full name while the Mapa de Simulações column says "CGD", and the
 * page compared them with an exact upper-case match.
 */
class BankNameMatcherTest extends TestCase
{
    /** @dataProvider samePairs */
    public function test_registered_names_match_the_map_columns(string $registered, string $column): void
    {
        $this->assertTrue(
            BankNameMatcher::matches($registered, $column),
            "{$registered} should match the {$column} column"
        );
    }

    public static function samePairs(): array
    {
        return [
            'CGD long name' => ['Caixa Geral de Depósitos', 'CGD'],
            'CGD unaccented' => ['caixa geral de depositos', 'cgd'],
            'BPI with banco' => ['Banco BPI', 'BPI'],
            'Santander Totta' => ['Banco Santander Totta', 'SANTANDER'],
            'Crédito Agrícola' => ['Crédito Agrícola', 'CA'],
            'CA with caixa' => ['Caixa de Crédito Agrícola', 'CA'],
            'Bankinter with suffix' => ['Bankinter Portugal, S.A.', 'BANKINTER'],
            'UCI' => ['UCI - Union de Créditos Inmobiliarios', 'UCI'],
            'unknown bank, same spelling' => ['Banco do Teste', 'BANCO DO TESTE'],
        ];
    }

    /** @dataProvider differentPairs */
    public function test_different_banks_do_not_match(string $a, string $b): void
    {
        $this->assertFalse(BankNameMatcher::matches($a, $b));
    }

    public static function differentPairs(): array
    {
        return [
            'CGD vs CA' => ['Caixa Geral de Depósitos', 'CA'],
            'BPI vs Bankinter' => ['Banco BPI', 'BANKINTER'],
            'empty never matches' => ['', 'CGD'],
        ];
    }

    public function test_canonical_folds_spelling_variants(): void
    {
        $this->assertSame('CGD', BankNameMatcher::canonical('Caixa Geral de Depósitos'));
        $this->assertSame('CA', BankNameMatcher::canonical('CA Crédito Agrícola'));
        $this->assertSame('', BankNameMatcher::canonical(null));
    }
}
