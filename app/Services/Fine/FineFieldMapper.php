<?php

namespace App\Services\Fine;

/**
 * Normalizes a FINE (Ficha de Informação Normalizada Europeia) extraction and
 * maps the canonical fields onto the Mapa de Simulações row columns.
 *
 * Pure, side-effect free — deliberately kept separate from the AI call so the
 * normalization + column mapping can be unit-tested without a network round trip.
 *
 * Money is normalized to a float; percentages to a float percentage value
 * (e.g. 1.5 for "1,5%"); the loan term to whole months. The values written back
 * onto the map are PT-formatted strings that mirror the editor's own onBlur
 * formatting (simFmtMoney / simFmtPct in Detail.jsx) so a prefilled cell looks
 * identical to one the GC typed by hand.
 */
class FineFieldMapper
{
    /**
     * Canonical FINE schema (Banco de Portugal Instrução 19/2017, Anexo I,
     * Parte A). key => normalization type.
     */
    public const FINE_FIELDS = [
        'mutuante_nome' => 'string',              // 1. Mutuante — Nome
        'montante_credito' => 'money',            // 3. Montante e moeda do empréstimo
        'moeda' => 'string',
        'prazo_meses' => 'months',                // 3. Duração do empréstimo
        'tipo_credito' => 'string',               // 3. Tipo de empréstimo
        'tipo_taxa' => 'string',                  // 3. Tipo de taxa de juro (fixa/variável/mista)
        'taeg' => 'percent',                      // 4. TAEG
        'tan' => 'percent',                       // 4. Taxa de juro (TAN)
        'spread' => 'percent',                    // 4. spread
        'indexante' => 'string',                  // 4. indexante (Euribor …)
        'indexante_valor' => 'percent',           // 4. valor do indexante
        'montante_total_reembolsar' => 'money',   // 3. Montante total a reembolsar (MTIC)
        'valor_imovel' => 'money',                // 3. Valor do imóvel para efeitos da ficha
        'racio_ltv' => 'percent',                 // 3. rácio montante/valor do imóvel (LTV)
        'prestacao' => 'money',                   // 6. Montante da prestação inicial
        'periodicidade' => 'string',              // 5. Periodicidade das prestações
        'numero_prestacoes' => 'int',             // 5. Número de prestações
        'seguro_vida' => 'money',                 // 8. Seguro de vida (valor)
        'seguro_multirriscos' => 'money',         // 8. Seguro multirriscos (valor)
        'comissoes' => 'string',                  // 4. Comissões / despesas
        'reembolso_antecipado' => 'string',       // 9. Reembolso antecipado
        'conta_obrigatoria' => 'string',          // 8. Conta de depósitos à ordem
    ];

    /**
     * FundingSimulationMap column (editor key) => [FINE field, output format].
     * Only columns that actually exist on the map are auto-filled.
     */
    public const MAP_COLUMNS = [
        'valorAquisicao'   => ['valor_imovel', 'money'],
        'valorEmprestimo'  => ['montante_credito', 'money'],
        'prestacao'        => ['prestacao', 'money'],
        'duracao'          => ['prazo_meses', 'years'],
        'seguroVida'       => ['seguro_vida', 'money'],
        'multirriscos'     => ['seguro_multirriscos', 'money'],
        'spread'           => ['spread', 'percent'],
        'euribor'          => ['tan', 'percent'], // UI row labelled "TAN"
    ];

    /**
     * Take the model's decoded JSON (a map of field => {value, confidence}) and
     * produce normalized extracted values, per-field confidence, and the map
     * column prefill.
     *
     * @param  array  $modelFields  Decoded JSON "fields" object from the model.
     * @return array{extracted: array, confidence: array, mapped: array}
     */
    public function normalize(array $modelFields): array
    {
        $extracted = [];
        $confidence = [];

        foreach (self::FINE_FIELDS as $field => $type) {
            $entry = $modelFields[$field] ?? null;
            $rawValue = null;
            $conf = null;

            if (is_array($entry)) {
                $rawValue = $entry['value'] ?? null;
                $conf = isset($entry['confidence']) ? (float) $entry['confidence'] : null;
            } elseif ($entry !== null) {
                // Model returned a bare scalar without a confidence wrapper.
                $rawValue = $entry;
            }

            $extracted[$field] = [
                'value' => $this->normalizeValue($rawValue, $type),
                'raw' => is_scalar($rawValue) ? (string) $rawValue : null,
            ];
            $confidence[$field] = $conf !== null ? max(0.0, min(1.0, $conf)) : null;
        }

        return [
            'extracted' => $extracted,
            'confidence' => $confidence,
            'mapped' => $this->mapToRow($extracted, $confidence),
        ];
    }

    /**
     * Build the prefill for the map row: only columns whose source FINE field
     * yielded a value. Each carries the PT-formatted string, the source field
     * name and the source field's confidence.
     *
     * @return array<string, array{value: string, source: string, confidence: ?float}>
     */
    public function mapToRow(array $extracted, array $confidence): array
    {
        $mapped = [];

        foreach (self::MAP_COLUMNS as $column => [$field, $format]) {
            $value = $extracted[$field]['value'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            $formatted = $this->formatForMap($value, $format);
            if ($formatted === null || $formatted === '') {
                continue;
            }

            $mapped[$column] = [
                'value' => $formatted,
                'source' => $field,
                'confidence' => $confidence[$field] ?? null,
            ];
        }

        return $mapped;
    }

    /**
     * Normalize a raw model value to a canonical typed value.
     *
     * @return string|float|int|null
     */
    public function normalizeValue($raw, string $type)
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return match ($type) {
            'money' => self::parseNumber($raw),
            'percent' => self::parsePercent($raw),
            'months' => self::parseMonths($raw),
            'years' => self::parseNumber($raw),
            'int' => (int) round(self::parseNumber($raw) ?? 0),
            default => trim((string) $raw),
        };
    }

    /**
     * Format a normalized value for a map cell, mirroring Detail.jsx's
     * simFmtMoney / simFmtPct so prefilled cells match hand-typed ones.
     */
    public function formatForMap($value, string $format): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($format) {
            'money' => self::formatMoneyPt((float) $value),
            'percent' => self::formatPercentPt((float) $value),
            'years' => self::formatYears((float) $value),
            default => trim((string) $value),
        };
    }

    /**
     * Parse a PT/EU-formatted number ("150.000,00 €", "150000.00", "3,5") into
     * a float. Ports the frontend's simParseNum so both sides agree.
     */
    public static function parseNumber($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }

        $s = preg_replace('/[€%\s]/u', '', (string) $v);
        $s = str_replace("\u{00A0}", '', $s); // non-breaking spaces

        $hasComma = str_contains($s, ',');
        $hasDot = str_contains($s, '.');

        if ($hasComma && $hasDot) {
            // European: dots are thousands, comma is decimal.
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif ($hasComma) {
            $s = str_replace(',', '.', $s);
        }

        $s = preg_replace('/[^0-9.\-]/', '', $s);
        if ($s === '' || $s === '-' || $s === '.') {
            return null;
        }

        return is_numeric($s) ? (float) $s : null;
    }

    /**
     * Parse a percentage into its numeric percent value. "1,5%" -> 1.5.
     * A bare fraction like "0,015" is treated as 1.5% when < 1 and no % sign.
     */
    public static function parsePercent($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }

        $raw = (string) $v;
        $hadPercent = str_contains($raw, '%');
        $n = self::parseNumber($raw);
        if ($n === null) {
            return null;
        }

        // "0,015" with no percent sign is a fraction -> 1.5%.
        if (! $hadPercent && $n > 0 && $n < 1) {
            $n *= 100;
        }

        return $n;
    }

    /** Parse a loan term into whole months. Accepts "360", "30 anos", "360 meses". */
    public static function parseMonths($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }

        $s = mb_strtolower((string) $v);
        $n = self::parseNumber($s);
        if ($n === null) {
            return null;
        }

        // "anos"/"ano"/"year" with no "mes" -> years, convert to months.
        if (preg_match('/an[eo]s?|year/u', $s) && ! preg_match('/mes|month/u', $s)) {
            return (int) round($n * 12);
        }

        return (int) round($n);
    }

    /** Mirror of simFmtMoney: "150000,00€" (no thousands separator). */
    public static function formatMoneyPt(float $n): string
    {
        return number_format(round($n * 100) / 100, 2, ',', '') . '€';
    }

    /** Mirror of simFmtPct: PT decimal + "%", trailing zeros trimmed. */
    public static function formatPercentPt(float $n): string
    {
        $s = number_format($n, 3, ',', '');
        // Trim trailing zeros after the decimal comma, then a dangling comma.
        if (str_contains($s, ',')) {
            $s = rtrim($s, '0');
            $s = rtrim($s, ',');
        }

        return $s . '%';
    }

    /** Convert months to the map's "Duração" (years). Whole years stay integers. */
    public static function formatYears(float $months): string
    {
        $years = $months / 12;
        if (abs($years - round($years)) < 0.001) {
            return (string) (int) round($years);
        }

        return number_format($years, 1, ',', '');
    }
}
