<?php

namespace App\Support;

/**
 * Canonical bank identity for the credit process, shared by every place that has
 * to decide "is this the same bank?".
 *
 * Two vocabularies exist side by side and never agreed with each other:
 *  - bank_contacts.bank_name / bank_fines.bank_name hold the registered name
 *    ("Caixa Geral de Depósitos", "Crédito Agrícola");
 *  - funding_simulation_maps.bank_name holds the short column header the GC
 *    types into the Mapa de Simulações ("CGD", "CA").
 *
 * The public bank-choice page used to key FINEs by mb_strtoupper(bank_name), so
 * a FINE registered under the long name never matched the "CGD" column and the
 * client saw a bank with no FINE (LF-1092 / anotação #30). Everything goes
 * through canonical() now.
 */
class BankNameMatcher
{
    /**
     * Canonical short code => the aliases that mean the same bank.
     *
     * Written the way a human would spell them; every alias is passed through
     * normalize() before it is compared (see lookup()), so "Banco BPI" here and
     * "banco bpi" in the database meet at the same normalized "bpi".
     *
     * NEVER add a bare, ambiguous first word. "caixa" alone used to live under
     * CGD and swallowed "Caixa de Crédito Agrícola" and "Caixa Económica
     * Montepio", which put a Crédito Agrícola FINE under the CGD column on the
     * client's page — a binding offer shown under the wrong bank, worse than
     * the missing link this class exists to fix. Aliases must be specific
     * enough that no other bank's name can start with them.
     */
    public const ALIASES = [
        'CGD' => ['cgd', 'caixa geral de depositos', 'caixa geral depositos', 'caixa geral'],
        'BPI' => ['bpi', 'banco bpi', 'bpi banco', 'banco bpi sa'],
        'SANTANDER' => ['santander', 'banco santander', 'santander totta', 'banco santander totta', 'banco santander consumer'],
        'UCI' => ['uci', 'union de creditos inmobiliarios', 'uci portugal'],
        // "caixa agricola" é como as FINEs (e as GCs) tratam o Crédito Agrícola
        // no dia a dia (LF-100132/LF-1108). Não é ambíguo: a CGD é "caixa
        // geral…" e o Montepio "caixa economica…" — nenhum outro banco começa assim.
        // A última forma é o nome legal registado, tal como consta da divulgação
        // ao consumidor (config/credit_intermediary.php) — repete "Caixa
        // Central" e por isso não batia com nenhum dos aliases do dia a dia nem
        // com o prefixo "caixa central de credito agricola mutuo". Era o único
        // dos sete mutuantes que o matcher não reconhecia pelo nome registado.
        'CA' => ['ca', 'credito agricola', 'caixa agricola', 'ca credito agricola', 'caixa credito agricola', 'caixa de credito agricola', 'caixa central de credito agricola mutuo', 'caixa central caixa central de credito agricola mutuo'],
        'BANKINTER' => ['bankinter', 'banco bankinter', 'bankinter portugal'],
        'NOVOBANCO' => ['novobanco', 'novo banco', 'nb'],
        'MILLENNIUM' => ['millennium', 'millennium bcp', 'bcp', 'banco comercial portugues'],
        'ABANCA' => ['abanca', 'abanca portugal'],
        'EUROBIC' => ['eurobic', 'banco bic', 'bic'],
        'CEMAH' => ['cemah', 'caixa economica montepio', 'montepio', 'banco montepio'],
    ];

    /** The pseudo-column of Transferência scenarios (the client's current loan). */
    public const PSEUDO_BANK = 'ATUAL';

    /**
     * Lowercase, unaccent and collapse punctuation/whitespace so "Crédito
     * Agrícola", "credito agricola" and "CRÉDITO  AGRÍCOLA," all compare equal.
     */
    public static function normalize(?string $name): string
    {
        $s = mb_strtolower(trim((string) $name));
        if ($s === '') {
            return '';
        }

        // Strip accents — Str::ascii keeps the base letters ("agrícola" ->
        // "agricola") and, unlike iconv//TRANSLIT, does NOT depend on LC_CTYPE:
        // sob LC_CTYPE=C (qualquer CLI/cron/queue worker sem locale) o iconv
        // transliterava "í" para "?" ou falhava, "agrícola" deixava de bater
        // com "agricola" e o matcher inteiro ficava ao sabor do ambiente
        // (resíduo da LF-100132). Str::ascii (voku/portable-ascii) é uma tabela
        // multibyte pura, igual em todos os ambientes — o espelho do
        // normalize('NFD') + strip de diacríticos do lado JS.
        $s = \Illuminate\Support\Str::ascii($s);
        $s = preg_replace('/[^a-z0-9]+/i', ' ', $s);
        $s = preg_replace('/\b(banco|bank|s\.?a\.?|sa|lda|portugal)\b/i', ' ', $s);

        return trim(preg_replace('/\s+/', ' ', mb_strtolower($s)));
    }

    /**
     * normalized alias => canonical code, longest alias first.
     *
     * Built once, at first use, by running every alias through normalize() —
     * the aliases are written in human spelling and normalize() strips
     * "banco"/"sa"/"portugal", so comparing against the raw table silently
     * matched nothing for half of them ("Banco BPI" normalizes to "bpi", which
     * the literal "banco bpi" could never equal).
     *
     * The ordering is what makes the prefix pass safe: the longest (most
     * specific) alias is tried first, so "caixa central de credito agricola
     * mutuo" resolves as CA and never as some shorter bank's prefix.
     *
     * @var array<string, string>|null
     */
    private static ?array $lookup = null;

    /** @return array<string, string> normalized alias => code */
    public static function lookup(): array
    {
        if (self::$lookup !== null) {
            return self::$lookup;
        }

        $lookup = [];
        foreach (self::ALIASES as $code => $aliases) {
            foreach ($aliases as $alias) {
                $normalized = self::normalize($alias);
                if ($normalized === '') {
                    continue;
                }
                // First declaration wins, so a collision cannot silently flip a
                // bank's identity depending on table order (a test asserts none).
                $lookup[$normalized] ??= $code;
            }
        }

        uksort($lookup, fn ($a, $b) => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        return self::$lookup = $lookup;
    }

    /**
     * The canonical code for a bank name. Unknown banks fall back to their own
     * normalized name upper-cased, so two spellings of the same unknown bank
     * still meet as long as they normalize alike.
     */
    public static function canonical(?string $name): string
    {
        $norm = self::normalize($name);
        if ($norm === '') {
            return '';
        }

        $lookup = self::lookup();

        if (isset($lookup[$norm])) {
            return $lookup[$norm];
        }

        // Prefix match ("cgd habitacao", "santander totta credito habitacao"),
        // most specific alias first.
        foreach ($lookup as $alias => $code) {
            if (str_starts_with($norm, $alias . ' ')) {
                return $code;
            }
        }

        return mb_strtoupper($norm);
    }

    /** Whether two bank names denote the same bank. */
    public static function matches(?string $a, ?string $b): bool
    {
        $ca = self::canonical($a);

        return $ca !== '' && $ca === self::canonical($b);
    }

    /**
     * Whether two bank names are confidently DIFFERENT banks.
     *
     * NOT the negation of matches(). matches() answers "definitely the same
     * bank?" and is false whenever either side is missing — negating it would
     * turn every blank or unreadable name into a conflict. This is the guarded
     * form, for callers that raise a warning on disagreement (the FINE
     * bank-mismatch banner): it stays silent unless BOTH sides name a real bank
     * and those banks differ.
     *
     * PSEUDO_BANK is excluded on either side: the "ATUAL" column of a
     * Transferência is the client's current loan, not a bank column, so
     * comparing it against any bank would flag forever.
     */
    public static function conflicts(?string $a, ?string $b): bool
    {
        $ca = self::canonical($a);
        $cb = self::canonical($b);

        if ($ca === '' || $cb === '' || $ca === self::PSEUDO_BANK || $cb === self::PSEUDO_BANK) {
            return false;
        }

        return $ca !== $cb;
    }

    /** Short display code for a registered bank name ("Banco BPI" -> "BPI"). */
    public static function short(?string $name): string
    {
        return self::canonical($name);
    }

    /**
     * Whether a Mapa de Simulações column header denotes the client's CURRENT
     * loan (the «ATUAL» baseline of a Transferência) rather than a bank offer.
     *
     * Exact «ATUAL» resolves via the canonical pseudo-bank; additionally, ANY
     * header whose normalized form contains the token "atual" (review 28/08:
     * a GC renames the column to "BCP ATUAL" to note which bank holds the
     * loan) counts as the baseline. Without the token rule, "BCP ATUAL"
     * canonicalizes to MILLENNIUM and a BCP FINE gets confidently suggested
     * onto the client's current loan — the savings baseline is lost.
     *
     * Shared rule: FineReportWriter::isCurrentLoanColumn() delegates here and
     * simBankIsCurrentLoan (resources/js/lib/simulationMap.js) mirrors it;
     * SimBankMatchParityTest pins the token on both sides.
     */
    public static function isCurrentLoan(?string $name): bool
    {
        if (self::canonical($name) === self::PSEUDO_BANK) {
            return true;
        }

        return (bool) preg_match('/\batual\b/u', self::normalize($name));
    }
}
