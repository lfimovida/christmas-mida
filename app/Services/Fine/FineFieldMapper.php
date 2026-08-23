<?php

namespace App\Services\Fine;

use App\Support\SimulationScenarioType;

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
 *
 * Two binding rules from the 20/08 meeting ("FINEs - Análise pela Mida") and
 * from Excel row 340 shape what may come out of here:
 *
 *  - D1/R1 — SELECTIVE extraction. A FINE is long and full of material the
 *    client does not need; only the rate structure (fixed period + rate,
 *    spread), the instalment, the seguro multirriscos, the escritura expenses
 *    and taxes, the term and the amount are captured.
 *  - D2/L1 — NO future variable-rate projection. The Euribor 2–3 years out is
 *    unknown, so a future instalment computed from today's index is misleading.
 *    Only the instalment the FINE states for the initial period is taken; the
 *    rest of the variable leg is communicated as SPREAD + rate STRUCTURE
 *    (estruturaTaxa), never as a number.
 *  - Row 340 — the FINE's own seguro de vida is IGNORED. The life premium on
 *    the map is ours (Real Vida simulator), never the bank's. See
 *    NEVER_MAPPED_FIELDS.
 */
class FineFieldMapper
{
    /**
     * Fields that describe the document/property and are shared by every offer
     * scenario inside it. key => normalization type.
     */
    public const DOCUMENT_FIELDS = [
        'mutuante_nome' => 'string',   // 1. Mutuante — Nome
        'moeda' => 'string',           // 3. Moeda do empréstimo
        'valor_imovel' => 'money',     // 3. Valor do imóvel para efeitos da ficha
    ];

    /**
     * Fields captured PER SCENARIO (per offer described in the FINE). This is
     * exactly the R1 set — nothing else is extracted.
     */
    public const SCENARIO_FIELDS = [
        'tipo_cenario' => 'string',              // one of SimulationScenarioType::keys()
        'montante_credito' => 'money',           // 3. Montante do empréstimo
        'prazo_meses' => 'months',               // 3. Duração do empréstimo
        'tipo_taxa' => 'string',                 // 3. fixa / variável / mista
        'taxa_fixa_meses' => 'months',           // duração do período de taxa fixa
        'taxa_fixa_taxa' => 'percent',           // taxa do período fixo
        'spread' => 'percent',                   // 4. spread
        'indexante' => 'string',                 // 4. indexante (Euribor 6M/12M)
        'tan' => 'percent',                      // 4. TAN do período inicial
        'prestacao' => 'money',                  // 6. prestação do período INICIAL
        'seguro_multirriscos' => 'money',        // 8. seguro multirriscos (mensal)
        'despesas_escritura' => 'money',         // 4./7. despesas de escritura
        'impostos_escritura' => 'money',         // impostos da escritura (IMT/IS)
        'comissoes_iniciais' => 'money',         // 4. comissões iniciais do banco
    ];

    /**
     * Canonical FINE schema = document-level + scenario-level. Kept as one flat
     * constant because a FINE that describes a single offer (and every
     * extraction stored before LF-343) arrives as a flat object.
     */
    public const FINE_FIELDS = self::DOCUMENT_FIELDS + self::SCENARIO_FIELDS;

    /**
     * Fields that must NEVER reach a map column, whatever the model returns.
     * seguro_vida: Excel row 340 — "O campo do seguro de vida da FINE não será
     * tido em conta, sendo que o seguro de vida aplicado é o nosso."
     */
    public const NEVER_MAPPED_FIELDS = ['seguro_vida'];

    /** Map columns that may never be auto-filled from a FINE (see above). */
    public const NEVER_MAPPED_COLUMNS = ['seguroVida'];

    /** Document-level FundingSimulationMap column => [FINE field, output format]. */
    public const DOCUMENT_MAP_COLUMNS = [
        'valorAquisicao' => ['valor_imovel', 'money'],
    ];

    /**
     * Per-scenario FundingSimulationMap column (editor key) => [FINE field, format].
     * Only columns that actually exist on the map are auto-filled.
     */
    public const SCENARIO_MAP_COLUMNS = [
        'valorEmprestimo' => ['montante_credito', 'money'],
        'prestacao' => ['prestacao', 'money'],
        'duracao' => ['prazo_meses', 'years'],
        'multirriscos' => ['seguro_multirriscos', 'money'],
        'outrasObrigacoes' => ['comissoes_iniciais', 'money'],
        'spread' => ['spread', 'percent'],
        'euribor' => ['tan', 'percent'], // UI row labelled "TAN"
    ];

    /** Backward-compatible alias: the flat column map (document + scenario). */
    public const MAP_COLUMNS = self::DOCUMENT_MAP_COLUMNS + self::SCENARIO_MAP_COLUMNS;

    /**
     * Take the model's decoded JSON and produce normalized extracted values,
     * per-field confidence, the per-scenario prefills and the flat prefill.
     *
     * Accepts both shapes:
     *  - { field: {value, confidence}, ..., cenarios: [ {field: {...}}, ... ] }
     *  - a flat object with no "cenarios" (a single-offer FINE, and every
     *    extraction produced before LF-343).
     *
     * @param  array  $modelFields  Decoded JSON "fields" object from the model.
     * @return array{extracted: array, confidence: array, mapped: array, scenarios: array}
     */
    public function normalize(array $modelFields): array
    {
        $rawScenarios = $modelFields['cenarios'] ?? $modelFields['scenarios'] ?? null;
        unset($modelFields['cenarios'], $modelFields['scenarios']);

        // No explicit scenario list: the flat object IS the single scenario.
        if (! is_array($rawScenarios) || $rawScenarios === []) {
            $rawScenarios = [$modelFields];
        }

        [$docExtracted, $docConfidence] = $this->normalizeFields($modelFields, self::DOCUMENT_FIELDS);
        $docMapped = $this->mapColumns($docExtracted, $docConfidence, self::DOCUMENT_MAP_COLUMNS);

        $scenarios = [];
        foreach ($rawScenarios as $rawScenario) {
            if (! is_array($rawScenario)) {
                continue;
            }
            $scenarios[] = $this->normalizeScenario($rawScenario, $docMapped);
        }
        $scenarios = $this->dedupeScenarios($scenarios);

        // Flat view = document fields + the FIRST scenario. Keeps the pre-LF-343
        // callers (and stored extractions) working unchanged.
        $first = $scenarios[0] ?? ['extracted' => [], 'confidence' => [], 'mapped' => []];

        return [
            'extracted' => $docExtracted + $first['extracted'],
            'confidence' => $docConfidence + $first['confidence'],
            'mapped' => $this->stripNeverMapped($docMapped + $first['mapped']),
            'scenarios' => $scenarios,
        ];
    }

    /**
     * Normalize one offer scenario and build its map-column prefill.
     *
     * @return array{type: ?string, label: ?string, extracted: array, confidence: array, mapped: array}
     */
    public function normalizeScenario(array $rawScenario, array $documentMapped = []): array
    {
        [$extracted, $confidence] = $this->normalizeFields($rawScenario, self::SCENARIO_FIELDS);

        // The model's own label wins; the bank's wording ("taxa mista") is the
        // fallback, and the indexante only decides when neither says anything.
        $type = SimulationScenarioType::fromText(
            ($extracted['tipo_cenario']['value'] ?? null) ?: ($extracted['tipo_taxa']['value'] ?? null),
            $extracted['indexante']['value'] ?? null
        );

        $mapped = $this->mapColumns($extracted, $confidence, self::SCENARIO_MAP_COLUMNS);

        // Escritura: the map has ONE cell for the deed cost (DPA), so the
        // expenses and the taxes of the escritura are added into it — both are
        // paid once, at the escritura, and R1 asks for both.
        $escritura = $this->sumEscritura($extracted, $confidence);
        if ($escritura !== null) {
            $mapped['custosOperacao'] = $escritura;
        }

        // D2: the structure of the rate replaces any projected instalment.
        $estrutura = $this->buildRateStructure($type, $extracted);
        if ($estrutura !== null) {
            $mapped['estruturaTaxa'] = $estrutura;
        }

        return [
            'type' => $type,
            'label' => SimulationScenarioType::label($type),
            'extracted' => $extracted,
            'confidence' => $confidence,
            'mapped' => $this->stripNeverMapped($documentMapped + $mapped),
        ];
    }

    /**
     * Normalize a raw {field: {value, confidence, basis}} object against a schema.
     *
     * @return array{0: array, 1: array}
     */
    private function normalizeFields(array $raw, array $schema): array
    {
        $extracted = [];
        $confidence = [];

        foreach ($schema as $field => $type) {
            $entry = $raw[$field] ?? null;
            $rawValue = null;
            $conf = null;
            $basis = null;

            if (is_array($entry)) {
                $rawValue = $entry['value'] ?? null;
                $conf = isset($entry['confidence']) ? (float) $entry['confidence'] : null;
                $basis = $entry['basis'] ?? null;
            } elseif ($entry !== null) {
                // Model returned a bare scalar without a confidence wrapper.
                $rawValue = $entry;
            }

            $value = $this->normalizeValue($rawValue, $type);

            // The Mapa de Simulações expects MONTHLY insurance premiums (they sit
            // next to the monthly prestação). The primary fix is the extraction
            // prompt; this is the safety net: if the model tagged an annual basis,
            // divide by 12 so an annual "354,14" becomes the ~29,51 monthly value.
            if ($value !== null && self::isInsuranceField($field) && self::isAnnualBasis($basis)) {
                $value = round(((float) $value) / 12, 2);
            }

            $extracted[$field] = [
                'value' => $value,
                'raw' => is_scalar($rawValue) ? (string) $rawValue : null,
            ];
            $confidence[$field] = $conf !== null ? max(0.0, min(1.0, $conf)) : null;
        }

        return [$extracted, $confidence];
    }

    /**
     * Build the prefill for a set of columns: only those whose source FINE field
     * yielded a value. Each carries the PT-formatted string, the source field
     * name and the source field's confidence.
     *
     * @return array<string, array{value: string, source: string, confidence: ?float}>
     */
    private function mapColumns(array $extracted, array $confidence, array $columns): array
    {
        $mapped = [];

        foreach ($columns as $column => [$field, $format]) {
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
     * Backward-compatible entry point (pre-LF-343 callers and tests): map a flat
     * extraction onto the map columns.
     */
    public function mapToRow(array $extracted, array $confidence): array
    {
        return $this->stripNeverMapped($this->mapColumns($extracted, $confidence, self::MAP_COLUMNS));
    }

    /** Escritura expenses + taxes, summed into the single "DPA" cell. */
    private function sumEscritura(array $extracted, array $confidence): ?array
    {
        $parts = [];
        foreach (['despesas_escritura', 'impostos_escritura'] as $field) {
            $value = $extracted[$field]['value'] ?? null;
            if ($value !== null && $value !== '') {
                $parts[$field] = (float) $value;
            }
        }
        if ($parts === []) {
            return null;
        }

        $confidences = array_filter(
            array_map(fn ($f) => $confidence[$f] ?? null, array_keys($parts)),
            fn ($c) => $c !== null
        );

        return [
            'value' => self::formatMoneyPt(array_sum($parts)),
            'source' => implode('+', array_keys($parts)),
            // The weakest source decides: a summed cell is only as sure as its
            // least certain part.
            'confidence' => $confidences === [] ? null : min($confidences),
        ];
    }

    /**
     * The rate STRUCTURE in words — what replaces the forbidden projection (D2).
     * "Fixa 24 meses a 3,1%, depois Euribor a 6 meses + spread 0,9%".
     */
    private function buildRateStructure(?string $type, array $extracted): ?array
    {
        $val = fn (string $f) => $extracted[$f]['value'] ?? null;

        $fixedMonths = $val('taxa_fixa_meses');
        $fixedRate = $val('taxa_fixa_taxa');
        $spread = $val('spread');
        $indexante = $val('indexante');

        $parts = [];
        if ($fixedMonths) {
            $parts[] = $fixedRate !== null
                ? sprintf('Fixa %d meses a %s', (int) $fixedMonths, self::formatPercentPt((float) $fixedRate))
                : sprintf('Fixa %d meses', (int) $fixedMonths);
        } elseif ($type === SimulationScenarioType::FIXA && $fixedRate !== null) {
            $parts[] = 'Fixa a ' . self::formatPercentPt((float) $fixedRate) . ' durante todo o prazo';
        }

        $variable = [];
        if ($indexante) {
            $variable[] = trim((string) $indexante);
        }
        if ($spread !== null) {
            $variable[] = 'spread ' . self::formatPercentPt((float) $spread);
        }
        if ($variable !== []) {
            $label = implode(' + ', $variable);
            $parts[] = $parts === [] ? $label : 'depois ' . $label;
        }

        if ($parts === []) {
            return null;
        }

        return [
            'value' => implode(', ', $parts),
            'source' => 'estrutura_taxa',
            'confidence' => null,
        ];
    }

    /**
     * Two scenarios of the same type are the same offer described twice; keep
     * the first (the FINE lists the headline offer first) and drop the copy so
     * the GC does not get duplicate tabs.
     */
    private function dedupeScenarios(array $scenarios): array
    {
        $seen = [];
        $out = [];
        foreach ($scenarios as $scenario) {
            $key = $scenario['type'] ?? null;
            if ($key !== null && isset($seen[$key])) {
                continue;
            }
            if ($key !== null) {
                $seen[$key] = true;
            }
            $out[] = $scenario;
        }

        return $out;
    }

    /** Drop any column the platform must never take from a FINE (row 340). */
    private function stripNeverMapped(array $mapped): array
    {
        foreach (self::NEVER_MAPPED_COLUMNS as $column) {
            unset($mapped[$column]);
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
     * A bare fraction like "0,015" is treated as 1.5% when < 0.1 and no % sign.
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

        // A bare fraction like "0,015" (no % sign, < 0.1) is a decimal fraction
        // -> 1.5%. But PT mortgage spreads are routinely 0.5–0.99% and the model
        // correctly returns them as the percentage number (0.75 -> 0.75%), so the
        // gate is < 0.1: below it we treat the value as a fraction, at/above it we
        // trust it as an already-expressed percentage.
        if (! $hadPercent && $n > 0 && $n < 0.1) {
            $n *= 100;
        }

        return $n;
    }

    /** Insurance premium fields that the Mapa expects on a MONTHLY basis. */
    public const INSURANCE_FIELDS = ['seguro_vida', 'seguro_multirriscos'];

    /** Whether a field is a seguro (insurance) premium normalized to monthly. */
    public static function isInsuranceField(string $field): bool
    {
        return in_array($field, self::INSURANCE_FIELDS, true);
    }

    /** Whether a model-supplied basis tag means the value is stated per year. */
    public static function isAnnualBasis($basis): bool
    {
        if (! is_string($basis) || $basis === '') {
            return false;
        }

        return (bool) preg_match('/anual|annual|ano|year/iu', $basis);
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
