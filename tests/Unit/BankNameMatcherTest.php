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
            // LF-1108/LF-100132: é assim que as FINEs (e as GCs) tratam o CA no
            // dia a dia — não pode gerar falso mismatch nem ficar sem sugestão.
            'Caixa Agrícola colloquial' => ['Caixa Agrícola', 'CA'],
            'Caixa Agrícola lowercase unaccented' => ['caixa agricola', 'CA'],
            'Caixa Agrícola with suffix' => ['Caixa Agrícola, S.A.', 'CA'],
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

    // ---- conflicts(): the FINE bank-mismatch warning ------------------------

    /**
     * The case the warning exists for: a FINE whose Secção 1 names one bank,
     * analysed under another bank's column of the Mapa de Simulações.
     */
    public function test_two_different_banks_conflict(): void
    {
        $this->assertTrue(BankNameMatcher::conflicts('Banco BPI, S.A.', 'CGD'));
        $this->assertTrue(BankNameMatcher::conflicts('Caixa de Crédito Agrícola', 'CGD'));
        $this->assertTrue(BankNameMatcher::conflicts('Novo Banco', 'MILLENNIUM'));
    }

    /**
     * The reason the comparison is canonical: the FINE carries the bank's full
     * registered name and the map column carries the short header the GC types.
     * A raw string compare would warn on every single FINE.
     */
    public function test_the_same_bank_spelled_differently_does_not_conflict(): void
    {
        $this->assertFalse(BankNameMatcher::conflicts('Banco Santander Totta, S.A.', 'SANTANDER'));
        $this->assertFalse(BankNameMatcher::conflicts('Caixa Geral de Depósitos', 'CGD'));
        $this->assertFalse(BankNameMatcher::conflicts('Caixa Central de Crédito Agrícola Mútuo, CRL', 'CA'));
        $this->assertFalse(BankNameMatcher::conflicts('Banco BPI', 'bpi'));
    }

    /**
     * Silent whenever it cannot be sure. conflicts() is NOT !matches(): an
     * unreadable mutuante_nome or an unnamed column must raise nothing, or the
     * banner shows up on every analysis and gets ignored on the day it is right.
     */
    public function test_an_unknown_side_never_conflicts(): void
    {
        $this->assertFalse(BankNameMatcher::conflicts(null, 'CGD'));
        $this->assertFalse(BankNameMatcher::conflicts('', 'CGD'));
        $this->assertFalse(BankNameMatcher::conflicts('   ', 'CGD'));
        $this->assertFalse(BankNameMatcher::conflicts('Banco BPI', null));
        $this->assertFalse(BankNameMatcher::conflicts('Banco BPI', ''));

        // ...but matches() still answers "same bank?" with false there, which is
        // exactly why the warning could not be built on top of it.
        $this->assertFalse(BankNameMatcher::matches(null, 'CGD'));
    }

    /**
     * "ATUAL" is the Transferência pseudo-column (the client's CURRENT loan),
     * not a bank column — any FINE analysed there would flag forever.
     */
    public function test_the_pseudo_bank_never_conflicts(): void
    {
        $this->assertFalse(BankNameMatcher::conflicts('Banco BPI', BankNameMatcher::PSEUDO_BANK));
        $this->assertFalse(BankNameMatcher::conflicts('Banco BPI', 'Atual'));
        $this->assertFalse(BankNameMatcher::conflicts(BankNameMatcher::PSEUDO_BANK, 'CGD'));
    }

    /**
     * Two spellings of a bank the alias table has never heard of still meet, so
     * an unlisted bank does not warn against its own column.
     */
    public function test_an_unlisted_bank_agrees_with_itself(): void
    {
        $this->assertFalse(BankNameMatcher::conflicts('Banco Primus', 'primus'));
        $this->assertTrue(BankNameMatcher::conflicts('Banco Primus', 'Banco CTT'));
    }

    /**
     * KNOWN LIMIT, asserted so it is not mistaken for a bug: normalize() strips
     * a glued "S.A." but not a "S. A." that punctuation-collapsing has already
     * split into two words, so an UNLISTED bank keeps a dangling "S A".
     *
     * Harmless for the 11 banks in ALIASES — the prefix pass resolves "Banco
     * BPI, S.A." to BPI regardless — so it costs at most one extra, dismissible
     * warning on a bank nobody has registered yet. Widening the strip would
     * change canonical() for the client bank-choice page too (#190), which is
     * not this change's business.
     */
    public function test_a_trailing_sa_is_absorbed_for_listed_banks_only(): void
    {
        $this->assertSame('BPI', BankNameMatcher::canonical('Banco BPI, S.A.'));
        $this->assertSame('PRIMUS S A', BankNameMatcher::canonical('Banco Primus, S.A.'));
    }

    /**
     * LF-1108 — a normalização NÃO pode depender do locale do processo. A
     * versão anterior usava iconv//TRANSLIT, cuja transliteração depende de
     * LC_CTYPE: sob "C" (qualquer CLI/cron/queue worker sem locale) "agrícola"
     * deixava de virar "agricola" e todos os nomes acentuados paravam de bater.
     * Str::ascii é uma tabela multibyte pura — o resultado é o mesmo em
     * qualquer ambiente.
     */
    public function test_normalization_is_locale_independent(): void
    {
        $previous = setlocale(LC_CTYPE, '0');

        try {
            setlocale(LC_CTYPE, 'C');

            $this->assertSame('caixa agricola', BankNameMatcher::normalize('Caixa Agrícola'));
            $this->assertSame('credito agricola', BankNameMatcher::normalize('Crédito Agrícola'));
            $this->assertSame('CA', BankNameMatcher::canonical('Caixa Agrícola'));
            $this->assertSame('CA', BankNameMatcher::canonical('CRÉDITO  AGRÍCOLA,'));
            $this->assertSame('CGD', BankNameMatcher::canonical('Caixa Geral de Depósitos'));
            $this->assertTrue(BankNameMatcher::matches('Caixa Agrícola', 'CA'));
            $this->assertFalse(BankNameMatcher::conflicts('Crédito Agrícola', 'CA'));
        } finally {
            if ($previous !== false) {
                setlocale(LC_CTYPE, $previous);
            }
        }
    }

    /**
     * Revisão 28/08 (F3): a coluna do empréstimo ATUAL nunca é um alvo de
     * banco — nem «ATUAL» exato, nem uma renomeada pela GC ("BCP ATUAL"), que
     * canonicaliza para MILLENNIUM e punha uma FINE do BCP por cima da
     * situação atual do cliente. A regra do token "atual" é a MESMA do
     * FineReportWriter (que delega aqui).
     *
     * @dataProvider currentLoanHeaders
     */
    public function test_current_loan_column_headers_are_recognized(string $header): void
    {
        $this->assertTrue(
            BankNameMatcher::isCurrentLoan($header),
            "\"{$header}\" denotes the client's current loan"
        );
    }

    public static function currentLoanHeaders(): array
    {
        return [
            'canonical pseudo-column' => ['ATUAL'],
            'lowercase' => ['atual'],
            'GC-renamed with bank' => ['BCP ATUAL'],
            'bank after the token' => ['Atual (BCP)'],
            'accented word' => ['Situação Atual'],
        ];
    }

    /** @dataProvider bankOfferHeaders */
    public function test_plain_bank_columns_are_not_current_loan(string $header): void
    {
        $this->assertFalse(
            BankNameMatcher::isCurrentLoan($header),
            "\"{$header}\" is a bank offer column, not the current loan"
        );
    }

    public static function bankOfferHeaders(): array
    {
        return [
            'plain BCP' => ['BCP'],
            'long registered name' => ['Caixa Geral de Depósitos'],
            'token inside a word' => ['Atualizado'],
            'empty header' => [''],
        ];
    }
}
