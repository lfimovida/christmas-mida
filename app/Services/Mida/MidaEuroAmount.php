<?php

namespace App\Services\Mida;

/**
 * LF-1830 / LF-1829 (revisão t3z) — um valor em euros que a Mida recebe do
 * modelo. O esquema diz `number`, mas nada o garante: «250.000» é 250 mil para
 * quem lê pt-PT e 250,00 € para a validação `numeric`. Aqui só passa o que tem
 * UMA leitura; o resto é recusado antes da pré-visualização, e a
 * pré-visualização mostra o valor já lido, o mesmo que é gravado.
 *
 * Aceita: 250000 · 250000.5 (número) · "250000" · "250.000" · "250 000" ·
 * "250.000,50" · "1500,5" · "1500.50" (ponto com 1–2 decimais). Recusa:
 * "1e5", "250,000", mais de 2 casas decimais, negativos, texto.
 */
final class MidaEuroAmount
{
    public static function parse(mixed $value): ?float
    {
        if (is_int($value)) {
            return $value >= 0 ? (float) $value : null;
        }
        if (is_float($value)) {
            return is_finite($value) && $value >= 0 && round($value, 2) == $value ? $value : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $s = trim(str_replace(["\u{00A0}", "\u{202F}", ' ', '€'], '', $value));
        $s = preg_replace('/eur(os)?$/i', '', $s);
        if (preg_match('/^\d+$/', $s)) {
            return (float) $s;
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $s)) {
            return (float) str_replace(['.', ','], ['', '.'], $s);
        }
        if (preg_match('/^\d+,\d{1,2}$/', $s)) {
            return (float) str_replace(',', '.', $s);
        }
        if (preg_match('/^\d+\.\d{1,2}$/', $s)) {
            return (float) $s;
        }

        return null;
    }

    /** «250 000,00 €» — o valor como foi lido. */
    public static function format(float $value, string $unit = '€'): string
    {
        return trim(number_format($value, 2, ',', ' ').' '.$unit);
    }
}
