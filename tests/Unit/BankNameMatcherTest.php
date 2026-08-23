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

    /**
     * Every alias must resolve to its own code. normalize() strips
     * "banco"/"sa"/"portugal", so comparing raw aliases left roughly half the
     * table unreachable ("Banco BPI" normalizes to "bpi"; the literal
     * "banco bpi" could never equal it) — "Novo Banco" and "BCP" in particular
     * fell through to their own names while the public page's display map
     * already expected NOVOBANCO and MILLENNIUM.
     *
     * @dataProvider everyAlias
     */
    public function test_every_alias_resolves_to_its_own_code(string $code, string $alias): void
    {
        $this->assertSame($code, BankNameMatcher::canonical($alias));
    }

    public static function everyAlias(): array
    {
        $cases = [];
        foreach (BankNameMatcher::ALIASES as $code => $aliases) {
            foreach ($aliases as $alias) {
                $cases["{$code}: {$alias}"] = [$code, $alias];
            }
        }

        return $cases;
    }

    /**
     * No normalized alias may belong to two DIFFERENT banks — that is what
     * would make canonical() depend on table order. Several aliases of the same
     * bank do collapse to one string ("Banco BPI", "BPI Banco" -> "bpi"); that
     * is normalize() doing its job, not an ambiguity.
     */
    public function test_no_alias_is_shared_between_two_banks(): void
    {
        $owners = [];
        foreach (BankNameMatcher::ALIASES as $code => $aliases) {
            foreach ($aliases as $alias) {
                $normalized = BankNameMatcher::normalize($alias);
                $this->assertNotSame('', $normalized, "Alias '{$alias}' normalizes to nothing");
                $this->assertSame(
                    $owners[$normalized] ?? $code,
                    $code,
                    "Alias '{$normalized}' is claimed by both {$owners[$normalized]} and {$code}"
                );
                $owners[$normalized] = $code;
            }
        }
        $this->assertNotEmpty($owners);
    }

    /**
     * The defect this class must never have again: a bank whose name merely
     * STARTS like another's resolving to that other bank. A Crédito Agrícola or
     * Montepio FINE shown under the CGD column is a binding offer attributed to
     * the wrong bank on the client's own comparison page.
     *
     * @dataProvider caixaFamily
     */
    public function test_the_caixa_family_is_never_folded_into_cgd(string $name, string $expected): void
    {
        $this->assertSame($expected, BankNameMatcher::canonical($name));
    }

    public static function caixaFamily(): array
    {
        return [
            'CGD itself' => ['Caixa Geral de Depósitos', 'CGD'],
            'CGD short form' => ['Caixa Geral', 'CGD'],
            'CGD with product' => ['CGD Habitação', 'CGD'],
            'Crédito Agrícola as a caixa' => ['Caixa de Crédito Agrícola', 'CA'],
            'CA central' => ['Caixa Central de Crédito Agrícola Mútuo', 'CA'],
            'Montepio as a caixa' => ['Caixa Económica Montepio', 'CEMAH'],
            // Bare "Caixa" is deliberately NOT an alias: it cannot tell these
            // banks apart, so it stays its own identity instead of guessing.
            'bare Caixa guesses nothing' => ['Caixa', 'CAIXA'],
        ];
    }

    /** The prefix pass must try the most specific alias first, not table order. */
    public function test_the_longest_alias_wins_the_prefix_match(): void
    {
        $this->assertSame('CA', BankNameMatcher::canonical('Caixa Central de Crédito Agrícola Mútuo, CRL'));
        $this->assertSame('CEMAH', BankNameMatcher::canonical('Caixa Económica Montepio Geral, Caixa Económica Bancária'));
        $this->assertSame('SANTANDER', BankNameMatcher::canonical('Banco Santander Totta — Crédito Habitação'));
    }
}
