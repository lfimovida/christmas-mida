<?php

namespace App\Support;

/**
 * The five rate scenarios of the Mapa de Simulações (LF-343).
 *
 * A FINE describes several offers for the same loan — variable rate indexed to
 * Euribor 6M, to Euribor 12M, mixed (fixed for an initial period, then
 * variable), fully fixed, and whatever else the bank puts on the table. The map
 * models each of them as a scenario of a given TYPE; the FINE extraction fills
 * every type the document actually describes and leaves the rest empty.
 *
 * A scenario with NO type is a legacy / free "multiopções" scenario — the
 * Transferência-only comparison of LF-303. Both live in the same list.
 */
class SimulationScenarioType
{
    public const VARIAVEL_6M = 'variavel_6m';
    public const VARIAVEL_12M = 'variavel_12m';
    public const MISTA = 'mista';
    public const FIXA = 'fixa';
    public const OUTROS = 'outros';

    /** Canonical key => label shown in the UI, the PDF and the client page. */
    public const LABELS = [
        self::VARIAVEL_6M => 'Taxa variável 6 meses',
        self::VARIAVEL_12M => 'Taxa variável 12 meses',
        self::MISTA => 'Taxa mista',
        self::FIXA => 'Taxa fixa',
        self::OUTROS => 'Outros',
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::LABELS);
    }

    public static function isValid(?string $key): bool
    {
        return $key !== null && array_key_exists($key, self::LABELS);
    }

    public static function label(?string $key): ?string
    {
        return self::LABELS[$key] ?? null;
    }

    /**
     * Best-effort mapping of whatever the model (or a human) wrote onto one of
     * the five keys. `$indexante` disambiguates a plain "variável": the FINE
     * names the index period ("Euribor a 6 meses") even when the offer table
     * only says "taxa variável".
     */
    public static function fromText(?string $text, ?string $indexante = null): ?string
    {
        $haystack = self::flatten($text);
        $index = self::flatten($indexante);

        if ($haystack === '' && $index === '') {
            return null;
        }

        // An explicit canonical key round-trips unchanged.
        if (self::isValid($haystack)) {
            return $haystack;
        }

        if (str_contains($haystack, 'mista')) {
            return self::MISTA;
        }
        if (str_contains($haystack, 'fixa') && ! str_contains($haystack, 'variavel')) {
            return self::FIXA;
        }

        if (str_contains($haystack, 'variavel') || str_contains($haystack, 'euribor') || $index !== '') {
            $period = self::indexPeriod($haystack) ?? self::indexPeriod($index);
            if ($period === 6) {
                return self::VARIAVEL_6M;
            }
            if ($period === 12) {
                return self::VARIAVEL_12M;
            }
            if (str_contains($haystack, 'variavel')) {
                return self::OUTROS;
            }
        }

        return $haystack === '' ? null : self::OUTROS;
    }

    /** Euribor period in months mentioned in the text, when it is 6 or 12. */
    private static function indexPeriod(string $flat): ?int
    {
        if ($flat === '') {
            return null;
        }
        if (preg_match('/\b(6|seis)\s*(m|mes|meses)?\b/', $flat)) {
            return 6;
        }
        if (preg_match('/\b(12|doze)\s*(m|mes|meses)?\b/', $flat)) {
            return 12;
        }

        return null;
    }

    private static function flatten(?string $text): string
    {
        $s = mb_strtolower(trim((string) $text));
        if ($s === '') {
            return '';
        }
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($ascii !== false) {
            $s = mb_strtolower($ascii);
        }

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9_]+/', ' ', $s)));
    }
}
