<?php

namespace App\Services\Fine;

use App\Services\CreditSimulatorService;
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
 *    NEVER_MAPPED_COLUMNS.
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
        'valor_imovel' => 'money',     // 3. Preço de aquisição do imóvel (NÃO a avaliação)
        'valor_avaliacao' => 'money',  // 3. Valor de avaliação do banco — só informativo, nunca vai para o mapa
        // LF-100380 — finalidade do empréstimo («aquisição», «aquisição e
        // obras»). Não preenche o mapa: só sugere o nome da oferta quando o
        // mesmo banco já tem FINE nesse cenário.
        'finalidade' => 'string',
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
     * Fields the model returns as a `parcelas` list that the system sums:
     * the escritura taxes (LF-100211 N2) and, since LF-100232, the DPA —
     * each bank bundles a different set of post-escritura costs into it —
     * and the bank's initial commissions, which the model started returning
     * as parts too (a real Santander FINE lost its Custos Contratuais 3/3).
     */
    public const PARCEL_FIELDS = ['impostos_escritura', 'despesas_escritura', 'comissoes_iniciais'];

    /**
     * Map columns that must NEVER be auto-filled from a FINE, whatever the
     * model returns. seguroVida: Excel row 340 — "O campo do seguro de vida da
     * FINE não será tido em conta, sendo que o seguro de vida aplicado é o
     * nosso."
     */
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
        // Despesas e impostos da escritura são linhas SEPARADAS: os impostos
        // (IMT / Imposto do Selo) não dependem do banco, por isso somá-los às
        // despesas inflacionava todas as colunas por igual e escondia a
        // diferença entre bancos, que é o que o mapa serve para mostrar.
        'custosOperacao' => ['despesas_escritura', 'money'],
        'impostosEscritura' => ['impostos_escritura', 'money'],
        'spread' => ['spread', 'percent'],
        'euribor' => ['tan', 'percent'], // UI row labelled "TAN"
    ];

    /** Backward-compatible alias: the flat column map (document + scenario). */
    public const MAP_COLUMNS = self::DOCUMENT_MAP_COLUMNS + self::SCENARIO_MAP_COLUMNS;

    private readonly FineValueChecks $checks;

    public function __construct(?FineValueChecks $checks = null)
    {
        $this->checks = $checks ?? new FineValueChecks();
    }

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
     * @param  array  $process  LF-100212 — o que o processo diz (['loan_amount' => …,
     *                          'financing_type' => …]): o pedido e o tipo de crédito.
     * @return array{extracted: array, confidence: array, mapped: array, scenarios: array}
     */
    public function normalize(array $modelFields, array $process = []): array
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
            $scenarios[] = $this->normalizeScenario($rawScenario, $docMapped, $process);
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
    public function normalizeScenario(array $rawScenario, array $documentMapped = [], array $process = []): array
    {
        [$extracted, $confidence] = $this->normalizeFields($rawScenario, self::SCENARIO_FIELDS);

        // LF-1724 — numa FINE variável, a taxa do 1.º período de revisão (até à
        // primeira revisão da Euribor a 6/12 meses) era lida como «período de
        // taxa fixa» e a oferta passava a «Taxa mista». Um período que não passa
        // do prazo do indexante é esse 1.º período, não uma parte fixa: sai, e o
        // tipo, a estrutura e a TAN inicial ficam os de uma taxa variável.
        // A taxa desse período não se perde: passa a TAN quando a TAN veio vazia.
        $firstRevisionTenor = $this->firstRevisionTenor($extracted);
        if ($firstRevisionTenor !== null) {
            if (($extracted['tan']['value'] ?? null) === null && ($extracted['taxa_fixa_taxa']['value'] ?? null) !== null) {
                $extracted['tan'] = $extracted['taxa_fixa_taxa'];
                $confidence['tan'] = $confidence['taxa_fixa_taxa'] ?? null;
            }
            unset($extracted['taxa_fixa_meses'], $extracted['taxa_fixa_taxa'], $confidence['taxa_fixa_meses'], $confidence['taxa_fixa_taxa']);
        }

        // The model's own label wins; the bank's wording ("taxa mista") is the
        // fallback, and the indexante only decides when neither says anything.
        $type = SimulationScenarioType::fromText(
            ($extracted['tipo_cenario']['value'] ?? null) ?: ($extracted['tipo_taxa']['value'] ?? null),
            $extracted['indexante']['value'] ?? null
        );

        // The numbers beat the wording. Real FINEs rarely use the word "mista":
        // the Santander one says "fixa nos primeiros 24 meses e depois
        // variável", which the text classifier reads as fixa or variável and
        // files the offer under the wrong tab on the client's comparison. A
        // fixed period SHORTER than the loan is a mixed rate by definition, and
        // one that lasts the whole loan is a fixed rate — no wording needed.
        $type = $this->typeFromRateShape($extracted) ?? $type;

        // LF-1724 — o tipo_cenario do modelo nasce da mesma leitura errada
        // (vê um «período fixo» e escreve «mista»): numa taxa variável lida
        // com o 1.º período de revisão, o tipo é o do indexante.
        if ($firstRevisionTenor !== null) {
            $type = match ($firstRevisionTenor) {
                6 => SimulationScenarioType::VARIAVEL_6M,
                12 => SimulationScenarioType::VARIAVEL_12M,
                default => SimulationScenarioType::OUTROS,
            };
        }

        // LF-100212 — a confiança do modelo não chega (responde 1,0 quase
        // sempre): valores fora do habitual ou incoerentes entre si também vão
        // para «Rever», com o motivo, pelo mesmo caminho (confiança ≤ 0,5). As
        // notas (montante vs. pedido) só informam: nem «Rever» nem confiança.
        ['review' => $review, 'notes' => $notes] = $this->checks->reasons($extracted, $process, $type);
        foreach (array_keys($review) as $field) {
            $confidence[$field] = min($confidence[$field] ?? 0.5, 0.5);
        }

        $mapped = $this->mapColumns($extracted, $confidence, self::SCENARIO_MAP_COLUMNS, $review, $notes);

        // LF-100131 — a TAN do mapa é a do período INICIAL, o mesmo da
        // mensalidade. Numa taxa mista o modelo devolveu por vezes a TAN do
        // período variável (Santander: 738,33€ a 2,8% fixa, TAN 3,336%).
        $initialTan = $this->initialPeriodTan($extracted, $confidence);
        if ($initialTan !== null) {
            // Só o valor muda: os motivos do «Rever» e as notas da TAN lida
            // (LF-100212) ficam na célula, e uma confiança já baixada por eles
            // não volta a subir com a da taxa fixa.
            $previous = $mapped['euribor'] ?? [];
            if (! empty($previous['review'])) {
                $initialTan['confidence'] = min($initialTan['confidence'] ?? 0.5, $previous['confidence'] ?? 0.5);
            }
            $mapped['euribor'] = $initialTan + array_intersect_key($previous, ['review' => true, 'notes' => true]);
        }

        // D2: the structure of the rate replaces any projected instalment.
        $estrutura = $this->buildRateStructure($type, $extracted);
        if ($estrutura !== null) {
            // A taxa fixa só chega ao mapa por aqui: os motivos dela vêm junto.
            if (! empty($review['taxa_fixa_taxa'])) {
                $estrutura['review'] = $review['taxa_fixa_taxa'];
            }
            $mapped['estruturaTaxa'] = $estrutura;
        }

        return [
            'type' => $type,
            'label' => SimulationScenarioType::label($type),
            'extracted' => $extracted,
            'confidence' => $confidence,
            'mapped' => $this->stripNeverMapped($documentMapped + $mapped),
            // LF-100212 — campo da FINE => motivos do «Rever» (vazio = nada a apontar).
            'review' => $review,
            'notes' => $notes,
        ] + (isset($rawScenario['_pages']) && is_array($rawScenario['_pages'])
            // LF-1524 — numa FINE lida por partes, as páginas de onde veio a oferta
            // («1–47»); só nessa leitura, por isso uma FINE normal fica igual.
            ? ['pages' => array_values(array_map('strval', $rawScenario['_pages']))]
            : []);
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

            $parcels = null;
            if (is_array($entry)) {
                $rawValue = $entry['value'] ?? null;
                $conf = isset($entry['confidence']) ? (float) $entry['confidence'] : null;
                $basis = $entry['basis'] ?? null;
                $parcels = $entry['parcelas'] ?? null;
            } elseif ($entry !== null) {
                // Model returned a bare scalar without a confidence wrapper.
                $rawValue = $entry;
            }

            $value = $this->normalizeValue($rawValue, $type);

            // Revisão P-1: nenhum montante nem taxa de uma FINE é negativo. Um
            // traço que chegue ao parser como sinal («– 200.000,00 €») dava
            // -200 000 € no mapa com confiança 1; fica vazio, para a GC.
            if (($type === 'money' || $type === 'percent') && $value !== null && (float) $value < 0) {
                $value = null;
            }

            // LF-100212 (N5): «0.05» sem unidade pode ser 0,05% ou 5% — fica o
            // número da percentagem (o que o prompt pede) e vai para «Rever».
            if ($type === 'percent' && self::isAmbiguousPercent($rawValue, $value)) {
                $conf = min($conf ?? 0.0, 0.5);
            }

            // LF-100211 (O2): a value the model DID send but that does not
            // parse as exactly one number ("30 anos (300 meses)", "3542.02 +
            // 2000") is dropped, never guessed — and flagged for review.
            if ($value === null && $rawValue !== null && $rawValue !== '') {
                $conf = 0.0;
            }

            // The Mapa de Simulações expects MONTHLY insurance premiums (they sit
            // next to the monthly prestação). Since LF-100211 the prompt no longer
            // asks the model to divide: it returns the document's value and its
            // basis, and the conversion happens HERE, once.
            if ($value !== null && self::isInsuranceField($field)) {
                if (self::isAnnualBasis($basis)) {
                    if ((float) $value < self::ANNUAL_PREMIUM_FLOOR) {
                        // Revisão M-4: «anual» num valor que só pode ser mensal —
                        // o modelo já dividiu e marcou a base do documento.
                        // Dividir outra vez dava um doze avos. Fica, para rever.
                        $conf = min($conf ?? 0.0, 0.5);
                    } else {
                        $value = round(((float) $value) / 12, 2);
                    }
                } elseif (! self::isMonthlyBasis($basis)) {
                    // Revisão M-4: sem base (ou com uma base descritiva, «anual
                    // (convertido para mensal)») não se sabe se é mensal — um
                    // prémio anual entrava no mapa como mensal com confiança
                    // 1,0. Não se converte; vai para «Rever».
                    $conf = min($conf ?? 0.0, 0.5);
                }
            }

            // LF-100211 (N2): o modelo somava o IMT e os Impostos do Selo e o
            // total variava 0,1–0,9 % entre execuções, sem aparecer em lado
            // nenhum do PDF. Agora devolve as parcelas e a soma é feita aqui.
            $summedParcels = null;
            if (in_array($field, self::PARCEL_FIELDS, true) && is_array($parcels) && $parcels !== []) {
                $summedParcels = self::sumParcels($parcels);
                if ($summedParcels === null) {
                    // Uma parcela ilegível ou em percentagem: fica o total do
                    // documento, se o houver (senão vazio), e vai para rever.
                    $conf = min($conf ?? 0.0, 0.5);
                } elseif ($value === null) {
                    $value = $summedParcels;
                } elseif (abs((float) $value - $summedParcels) > 0.01) {
                    // Revisão L-14: o total que o DOCUMENTO indica fica; uma soma
                    // das parcelas que não bate só o assinala para rever.
                    $conf = min($conf ?? 0.0, 0.5);
                }
            }

            $extracted[$field] = [
                'value' => $value,
                'raw' => is_scalar($rawValue) ? (string) $rawValue : null,
            ];
            if (in_array($field, self::PARCEL_FIELDS, true) && is_array($parcels) && $parcels !== []) {
                $extracted[$field]['parcelas'] = array_values(array_filter(
                    array_map(fn ($parcel) => is_array($parcel) ? self::parcelAmount($parcel) : $parcel, $parcels),
                    'is_scalar'
                ));
            }
            $confidence[$field] = $conf !== null ? max(0.0, min(1.0, $conf)) : null;
        }

        return [$extracted, $confidence];
    }

    /**
     * Build the prefill for a set of columns: only those whose source FINE field
     * yielded a value. Each carries the PT-formatted string, the source field
     * name and the source field's confidence.
     *
     * LF-100212: a cell whose source field failed a FineValueChecks check also
     * carries `review` — the reasons, in pt-PT, that the review dialog shows —
     * and an informative check carries `notes` (no «Rever», no confidence cap).
     *
     * @return array<string, array{value: string, source: string, confidence: ?float, review?: list<string>, notes?: list<string>}>
     */
    private function mapColumns(array $extracted, array $confidence, array $columns, array $review = [], array $notes = []): array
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
            if (! empty($review[$field])) {
                $mapped[$column]['review'] = $review[$field];
            }
            if (! empty($notes[$field])) {
                $mapped[$column]['notes'] = $notes[$field];
            }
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

    /**
     * The index NAME without any rate the document quotes alongside it:
     * "Euribor a 6 meses (2,536%)" -> "Euribor a 6 meses". The period ("6
     * meses", "3M") is part of the name and survives; percentages do not.
     *
     * #190 review H-3: subtracting the value only worked when it carried a "%",
     * so "Euribor 6M 2,536" and "Euribor a 6 meses - 2,536" republished today's
     * Euribor into a field the client reads as the structure of a 30-year loan
     * — the very thing D2 forbids, one step removed. The primary pass now
     * EXTRACTS the name (index + period) instead of trying to subtract the
     * value; the old stripping stays as the fallback for other indices, plus a
     * final pass that drops any bare number left trailing the name.
     */
    public static function indexNameOnly(string $indexante): string
    {
        // Parenthesised asides usually hold the quoted value; drop them whole.
        $s = preg_replace('/\([^)]*\)/u', ' ', $indexante);

        // Euribor — the index of essentially every Portuguese FINE. Rebuild the
        // name from the period so that whatever the document glued on is
        // discarded rather than pattern-matched away: "Euribor 6M",
        // "EURIBOR a 6 meses: 2,536", "Euribor 6 month" -> "Euribor a 6 meses".
        if (preg_match('/euribor\D{0,12}?(\d{1,2})\s*(m\b|mes|meses|month|months)/iu', $s, $m)) {
            return 'Euribor a ' . (int) $m[1] . ' meses';
        }

        // Any remaining explicit percentage ("de 2,536%", "= 2.536 %").
        $s = preg_replace('/\b(de|em|a)?\s*-?\d+[.,]?\d*\s*%/iu', ' ', $s);
        $s = trim(preg_replace('/\s+/u', ' ', $s));

        // Belt and braces: a bare decimal trailing the name is a quoted value,
        // never part of an index name ("Lisbor 3 meses 2,41" -> the "2,41"
        // goes; the period "3 meses" is protected by its unit).
        $s = preg_replace('/[\s,;:+=-]*\b-?\d+[.,]\d+\s*$/u', '', $s);
        $s = preg_replace('/[\s,;:+=-]+$/u', '', trim($s));

        return trim($s);
    }

    /**
     * The shape of the rate decides the scenario when the numbers are there:
     * a fixed period shorter than the loan is a mixed rate, one that covers the
     * whole loan is a fixed rate. Returns null when there is no fixed period to
     * reason about, leaving the text classifier in charge.
     */
    /** #1033 — pontos percentuais: 3,40 e 3,4 são a mesma taxa; 1,9 e 3,4 não. */
    private const SAME_RATE_TOLERANCE = 0.05;

    /**
     * LF-1724 — the index tenor in months when the «fixed period» the model read
     * is only the first revision period of a variable rate: it is no longer
     * than the tenor (6 months for Euribor a 6 meses) and the document's own
     * wording (`tipo_taxa`, «tal como o documento a designa») does not say
     * «mista» or «fixa». `tipo_cenario` is not asked: it is the model's label,
     * born of the same misreading. A fixed period longer than the tenor is a
     * real fixed leg (Santander: «fixa nos primeiros 24 meses e depois
     * variável»). Null otherwise.
     */
    private function firstRevisionTenor(array $extracted): ?int
    {
        $fixedMonths = (float) ($extracted['taxa_fixa_meses']['value'] ?? 0);
        if ($fixedMonths <= 0) {
            return null;
        }

        $wording = self::flatText($extracted['tipo_taxa']['value'] ?? null);
        if (str_contains($wording, 'mista') || str_contains($wording, 'fixa')) {
            return null;
        }

        // #1033 a1 (t43): a promoção real — «1,9% fixa nos primeiros 6 meses,
        // depois Euribor 6M + spread» — também cabe no prazo do indexante. O que
        // a distingue do 1.º período de revisão é a taxa: a do 1.º período É a
        // TAN; uma taxa fixa diferente da TAN é uma perna fixa a sério e fica
        // mista, como no main. Sem uma das duas não há como comparar: a taxa
        // fixa sozinha passa a TAN (abaixo), a TAN sozinha não decide nada.
        $fixedRate = $extracted['taxa_fixa_taxa']['value'] ?? null;
        $tan = $extracted['tan']['value'] ?? null;
        if (is_numeric($fixedRate) && is_numeric($tan) && abs((float) $fixedRate - (float) $tan) > self::SAME_RATE_TOLERANCE) {
            return null;
        }

        $tenor = self::indexTenorMonths($extracted['indexante']['value'] ?? null)
            ?? match (self::flatText($extracted['tipo_cenario']['value'] ?? null)) {
                SimulationScenarioType::VARIAVEL_6M => 6,
                SimulationScenarioType::VARIAVEL_12M => 12,
                default => null,
            };

        return $tenor !== null && $fixedMonths <= $tenor ? $tenor : null;
    }

    /**
     * Months of a Euribor tenor: «Euribor a 6 meses», «Euribor 12M», «E6M»,
     * «seis meses», «180 dias», «semestral», «Euribor 6-meses», a bare
     * «Euribor 6». Null when it is not a Euribor or names no tenor.
     */
    public static function indexTenorMonths(?string $indexante): ?int
    {
        $flat = str_replace(['-', '_'], ' ', self::flatText($indexante));
        if (! str_contains($flat, 'euribor') && ! preg_match('/\be(1|3|6|12)m\b/', $flat)) {
            return null;
        }
        $flat = str_replace(['tres', 'seis', 'doze', ' um mes', ' um ano', ' 1 ano'], ['3', '6', '12', ' 1 mes', ' 12 meses', ' 12 meses'], $flat);

        // #1033 delta review: the stated tenor first. A day-count note («base
        // 360 dias»), «revisão anual» or «média mensal» elsewhere in the text
        // must not beat «a 6 meses».
        if (preg_match('/\be(1|3|6|12)m\b/', $flat, $m)
            || preg_match('/euribor\D{0,4}\b(1|3|6|12)\s*(m|mes|meses|month|months)\b/', $flat, $m)
            || preg_match('/euribor\D{0,4}\b(1|3|6|12)\b(?!\s*[,.]?\d*\s*%)(?!\s*[,.]\d)/', $flat, $m)) {
            return (int) $m[1];
        }

        // Fallbacks, only right after «euribor»: «Euribor a 180 dias», «Euribor semestral».
        if (preg_match('/euribor\D{0,4}\b(30|90|180|360|365)\s*dias\b/', $flat, $m)) {
            return ['30' => 1, '90' => 3, '180' => 6, '360' => 12, '365' => 12][$m[1]];
        }
        if (preg_match('/euribor\s+(?:a\s+)?(trimestral|semestral)\b/', $flat, $m)) {
            return $m[1] === 'semestral' ? 6 : 3;
        }

        return null;
    }

    private static function flatText(?string $text): string
    {
        $s = mb_strtolower(trim((string) $text));
        $ascii = $s === '' ? '' : @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);

        return $ascii === false ? $s : (string) $ascii;
    }

    private function typeFromRateShape(array $extracted): ?string
    {
        $fixedMonths = $extracted['taxa_fixa_meses']['value'] ?? null;
        if ($fixedMonths === null || (float) $fixedMonths <= 0) {
            return null;
        }

        $termMonths = $extracted['prazo_meses']['value'] ?? null;
        if ($termMonths === null || (float) $termMonths <= 0) {
            // No term to compare against: a stated fixed period still means the
            // offer has a fixed leg, but not whether anything follows it.
            return null;
        }

        return (float) $fixedMonths < (float) $termMonths
            ? SimulationScenarioType::MISTA
            : SimulationScenarioType::FIXA;
    }

    /**
     * LF-100131 — the TAN cell when the extracted TAN is NOT the initial period's.
     *
     * An offer with a fixed leg starts at the fixed rate, so its initial TAN is
     * `taxa_fixa_taxa`. The model sometimes returns the VARIABLE period's TAN in
     * `tan` instead (Santander: instalment 738,33€ = 204.000€ at 2,8% over 444
     * months, TAN 3,336%), which pairs an instalment and a TAN from different
     * periods in the same map column.
     *
     * Only overridden when the instalment proves it: the fixed rate reproduces
     * the extracted instalment and the extracted TAN does not. Without an
     * instalment, amount and term to check against, or when the two disagree in
     * any other way (a real BPI map: TAN 2,65% matches 372,13€, «fixa 36 meses
     * a 3,6%» does not), the extracted TAN stays as it is. A missing TAN stays
     * missing: the GC fills it in.
     *
     * @return array{value: string, source: string, confidence: ?float}|null
     */
    private function initialPeriodTan(array $extracted, array $confidence): ?array
    {
        $val = fn (string $f) => $extracted[$f]['value'] ?? null;

        $fixedMonths = $val('taxa_fixa_meses');
        $fixedRate = $val('taxa_fixa_taxa');
        $tan = $val('tan');
        if (! $fixedMonths || (float) $fixedMonths <= 0 || $fixedRate === null || $tan === null) {
            return null;
        }
        if (abs((float) $fixedRate - (float) $tan) < 0.0005) {
            return null;
        }

        $principal = $val('montante_credito');
        $months = $val('prazo_meses');
        $instalment = $val('prestacao');
        if (! $principal || ! $months || ! $instalment || (float) $principal <= 0 || (int) $months <= 0 || (float) $instalment <= 0) {
            return null;
        }

        // Rounding of the rate and of the instalment in the document: half a
        // percent of the instalment, never less than 1€.
        $tolerance = max(1.0, (float) $instalment * 0.005);
        // The instalment is read WITH the stamp duty on the interest (4%, LF-100612),
        // so it may sit above the pure annuity by 4% of the first month's interest:
        // either one counts as reproducing the document.
        $offBy = function ($rate) use ($principal, $months, $instalment) {
            $annuity = CreditSimulatorService::annuityPayment((float) $principal, (float) $rate, (int) $months);
            $stamp = 0.04 * (float) $principal * (float) $rate / 100 / 12;

            return min(abs($annuity - (float) $instalment), abs($annuity + $stamp - (float) $instalment));
        };

        if ($offBy($fixedRate) > $tolerance || $offBy($tan) <= $tolerance) {
            return null;
        }

        $formatted = $this->formatForMap($fixedRate, 'percent');
        if ($formatted === null || $formatted === '') {
            return null;
        }

        return [
            'value' => $formatted,
            'source' => 'taxa_fixa_taxa',
            'confidence' => $confidence['taxa_fixa_taxa'] ?? null,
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

        $termMonths = $val('prazo_meses');
        // A "fixed period" that covers the whole loan is just a fixed rate —
        // saying "Fixa 360 meses" invites the client to look for what follows.
        $fixedIsWholeTerm = $fixedMonths && $termMonths && (float) $fixedMonths >= (float) $termMonths;

        $parts = [];
        if ($fixedMonths && ! $fixedIsWholeTerm) {
            $parts[] = $fixedRate !== null
                ? sprintf('Fixa %d meses a %s', (int) $fixedMonths, self::formatPercentPt((float) $fixedRate))
                : sprintf('Fixa %d meses', (int) $fixedMonths);
        } elseif ($fixedIsWholeTerm || $type === SimulationScenarioType::FIXA) {
            $parts[] = $fixedRate !== null
                ? 'Fixa a ' . self::formatPercentPt((float) $fixedRate) . ' durante todo o prazo'
                : 'Fixa durante todo o prazo';
        }

        // A loan fixed for its whole term has no variable leg to describe, even
        // when the document happens to quote a spread elsewhere.
        $variable = [];
        if ($fixedIsWholeTerm) {
            $indexante = null;
            $spread = null;
        }
        if ($indexante) {
            // Only the NAME of the index ("Euribor a 6 meses"), never the value
            // the FINE quotes next to it ("Euribor a 6 meses (2,536%)"). Today's
            // Euribor in a field the client reads as the structure of a 30-year
            // loan is the same misleading number D2 forbids, one step removed.
            $variable[] = self::indexNameOnly((string) $indexante);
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
     * Drop only scenarios that are the SAME OFFER described twice — identical
     * mapped values, which is what a FINE repeating its headline offer in a
     * summary table produces.
     *
     * Sharing a type is not enough: "outros" is a catch-all, so two genuinely
     * different offers (Euribor 3M at 0,90% and Euribor 1M at 1,10%) both land
     * there, and dropping the second would silently lose an offer the bank
     * made. Same-type survivors get a numbered label so the GC can tell the
     * tabs apart.
     */
    private function dedupeScenarios(array $scenarios): array
    {
        $seenPayloads = [];
        $kept = [];

        foreach ($scenarios as $scenario) {
            $fingerprint = json_encode(array_map(
                fn ($cell) => $cell['value'] ?? null,
                $scenario['mapped'] ?? []
            ));

            // An empty scenario carries no offer at all — never keep a second one.
            if (isset($seenPayloads[$fingerprint])) {
                continue;
            }
            $seenPayloads[$fingerprint] = true;
            $kept[] = $scenario;
        }

        // Number the labels of any type that survived more than once.
        $countsByType = [];
        foreach ($kept as $scenario) {
            $type = $scenario['type'] ?? null;
            if ($type !== null) {
                $countsByType[$type] = ($countsByType[$type] ?? 0) + 1;
            }
        }

        $seenByType = [];
        foreach ($kept as $index => $scenario) {
            $type = $scenario['type'] ?? null;
            if ($type === null || ($countsByType[$type] ?? 0) < 2) {
                continue;
            }
            $seenByType[$type] = ($seenByType[$type] ?? 0) + 1;
            $kept[$index]['label'] = trim(($scenario['label'] ?? '') . ' ' . $seenByType[$type]);
        }

        return $kept;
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
            'money' => self::parseMoney($raw),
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
     *
     * LF-100211 (O2) — strict: a string must hold EXACTLY ONE number. It used
     * to strip every non-digit and glue the rest together, so "30 anos (360
     * meses)" became 30360 and "3542.02 + 2000" became 3542.022 — silently
     * wrong numbers on the map. Two numbers now give null. With both separators
     * the LAST one is the decimal ("200,000.00" is 200000, not 200); a
     * separator repeated ("1.234.567") is grouping.
     */
    public static function parseNumber($v): ?float
    {
        return self::parseStrict($v, false);
    }

    /**
     * A money amount. Like parseNumber, plus the PT thousands reading of a
     * dot-only group ("200.000" is 200 000 €, "1.010" is 1 010 €) — an amount
     * of money in a FINE is never written with three decimals. A comma-only
     * group of three ("200,000") could be either convention: null, for review.
     */
    public static function parseMoney($v): ?float
    {
        if (is_string($v) && preg_match('/^\s*(?:€|EUR)?\s*\d{1,3},\d{3}\s*(?:€|EUR|euros?)?\s*$/iu', $v)) {
            return null;
        }

        return self::parseStrict($v, true);
    }

    private static function parseStrict($v, bool $dotThousands): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (! is_scalar($v)) {
            return null;
        }

        $text = (string) $v;

        // Revisão P-1 / S-1: «rótulo – valor» («Spread – 0,85 %», «Montante -
        // 200.000,00 €») — fica só o valor, a seguir ao último separador. O
        // rótulo só pode ter algarismos entre parênteses («(Secção 4) – 0,85 %»);
        // fora deles («3542.02 + IS – 1600») continuam a ser dois números.
        if (preg_match_all('/[\p{L})]\s*[\x{2012}\x{2013}-]\s+(?=\d)/u', $text, $separators, PREG_OFFSET_CAPTURE)) {
            $last = end($separators[0]);
            preg_match('/[\x{2012}\x{2013}-]/u', $last[0], $dash, PREG_OFFSET_CAPTURE);
            $label = substr($text, 0, $last[1] + $dash[0][1]);
            if (! preg_match('/\d/', (string) preg_replace('/\([^)]*\)/u', '', $label))) {
                $text = substr($text, $last[1] + strlen($last[0]));
            }
        }

        // Revisão S-1: um traço tipográfico (U+2012 figura, U+2013 meia-risca)
        // seguido de espaço é um separador, nunca um sinal («‒ 0,85 %» = 0,85).
        // O sinal de menos (U+2212) e o hífen continuam a ser sinais.
        $text = preg_replace('/[\x{2012}\x{2013}]\s+(?=\d)/u', ' ', $text);

        // Revisão L-8: o sinal «−» (U+2212, e os traços que os PDFs usam) e um
        // sinal separado do número («- 5») são negativos — «-5», não «5».
        $text = preg_replace(['/[\x{2212}\x{2012}\x{2013}]/u', '/-\s+(?=\d)/u'], ['-', '-'], $text);

        // Grupos numéricos: milhares separados por espaço ("350 000,00") são
        // UM grupo; tudo o resto que não é dígito/separador separa grupos.
        preg_match_all(
            '/-?\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|-?\d[\d.,]*/u',
            (string) $text,
            $m
        );
        $groups = $m[0];
        if (count($groups) !== 1) {
            return null;
        }

        $s = rtrim(preg_replace('/[ \x{00A0}\x{202F}]/u', '', $groups[0]), '.,');
        $negative = str_starts_with($s, '-');
        $s = ltrim($s, '-');

        $commas = substr_count($s, ',');
        $dots = substr_count($s, '.');

        if ($commas && $dots) {
            $s = strrpos($s, ',') > strrpos($s, '.')
                ? str_replace(',', '.', str_replace('.', '', $s))   // PT: 1.234,56
                : str_replace(',', '', $s);                        // EN: 1,234.56
        } elseif ($commas > 1) {
            $s = str_replace(',', '', $s);                         // 1,234,567
        } elseif ($commas === 1) {
            $s = str_replace(',', '.', $s);                        // 1234,56
        } elseif ($dots > 1) {
            $s = str_replace('.', '', $s);                         // 1.234.567
        } elseif ($dots === 1 && $dotThousands && preg_match('/^\d{1,3}\.\d{3}$/', $s)) {
            $s = str_replace('.', '', $s);                         // 200.000 (dinheiro)
        }

        if ($s === '' || ! is_numeric($s)) {
            return null;
        }

        return $negative ? -(float) $s : (float) $s;
    }

    /** O montante de uma parcela-objeto: `valor`, `value` ou `montante`. */
    private static function parcelAmount(array $parcel)
    {
        return $parcel['valor'] ?? $parcel['value'] ?? $parcel['montante'] ?? null;
    }

    /**
     * LF-100211 (N2) — the sum of a list of money parcels, to the cent; null
     * when any parcel is not exactly one readable amount.
     */
    public static function sumParcels(array $parcels): ?float
    {
        $total = 0.0;
        foreach ($parcels as $parcel) {
            // Revisão L-14: parcelas enviadas como objetos ({descricao, valor}).
            if (is_array($parcel)) {
                $parcel = self::parcelAmount($parcel);
            }
            // Revisão L-13: uma parcela copiada como TAXA («0,8%») não é
            // dinheiro — somá-la dava 3542,82€ com confiança 1,0 e o valor do
            // Selo perdia-se. Não se soma; a GC preenche.
            if (is_string($parcel) && str_contains($parcel, '%')) {
                return null;
            }
            $n = self::parseMoney($parcel);
            // Revisão P-1: uma parcela negativa era subtraída ao total.
            if ($n === null || $n < 0) {
                return null;
            }
            $total += $n;
        }

        return round($total, 2);
    }

    /**
     * Parse a percentage into its numeric percent value. "1,5%" -> 1.5,
     * "0,050%" -> 0.05, "0,5 p.p." -> 0.5, and a bare 0.75 -> 0.75.
     *
     * LF-100212 (N5) — the number is always the percentage itself, as the FINE
     * states it and as the prompt asks the model to return it. A bare value
     * below 0.1 used to be read as a decimal fraction and multiplied by 100, so
     * a spread of «0,050%» (0.05 from the model) reached the map as 5%. Whether
     * a bare small value is ambiguous is isAmbiguousPercent's call, not a guess
     * made here.
     */
    public static function parsePercent($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }

        return self::parseNumber($v);
    }

    /**
     * LF-100212 — a rate with no unit («%», «p.p.») below 0.1 could be the
     * percentage (0.05 = 0,05%) or a decimal fraction (0.05 = 5%). No real FINE
     * rate sits there (DEV, 26/10: spreads 0,5–1,99%, TAN 2,25–4,55%), so it is
     * kept as the prompt asks — a percentage — and sent to «Rever».
     */
    public static function isAmbiguousPercent($raw, ?float $value): bool
    {
        if ($value === null || $value <= 0 || $value >= 0.1) {
            return false;
        }

        return ! (is_string($raw) && preg_match('/%|\bp\.?\s?p\b\.?/iu', $raw));
    }

    /** Insurance premium fields that the Mapa expects on a MONTHLY basis. */
    public const INSURANCE_FIELDS = ['seguro_vida', 'seguro_multirriscos'];

    /**
     * Revisão M-4 — abaixo disto um prémio «anual» de multirriscos não é
     * plausível (5 €/mês): é um valor já mensal com a base do documento. Um
     * multirriscos de habitação custa tipicamente 100–500 €/ano (8–40 €/mês).
     */
    public const ANNUAL_PREMIUM_FLOOR = 60.0;

    /** Whether a field is a seguro (insurance) premium normalized to monthly. */
    public static function isInsuranceField(string $field): bool
    {
        return in_array($field, self::INSURANCE_FIELDS, true);
    }

    /**
     * Whether a model-supplied basis tag means the value is stated per year.
     *
     * LF-100211 (O2) — the tag must BE the basis, not mention it: "anual
     * (convertido para mensal)" used to match /anual/ and a value the model had
     * already divided was divided by 12 a second time.
     */
    public static function isAnnualBasis($basis): bool
    {
        return is_string($basis)
            && in_array(mb_strtolower(trim($basis)), ['anual', 'annual', 'ano', 'por ano', 'year', 'yearly'], true);
    }

    /** Whether a basis tag says the value is already monthly. */
    public static function isMonthlyBasis($basis): bool
    {
        return is_string($basis)
            && in_array(mb_strtolower(trim($basis)), ['mensal', 'monthly', 'mes', 'mês', 'por mês', 'por mes', 'month'], true);
    }

    /**
     * Parse a loan term into whole months. Accepts "360", "30 anos", "360 meses".
     *
     * LF-100211 (O2) — "30 anos (360 meses)" and "360 meses (30 anos)" are the
     * same term said twice: 360. When the two disagree ("30 anos (300 meses)")
     * nothing is guessed — null.
     */
    public static function parseMonths($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        // Revisão L-8: um prazo é sempre positivo — «-12» ou «0» não são prazos.
        if (is_int($v) || is_float($v)) {
            return $v > 0 ? (int) round($v) : null;
        }

        $s = mb_strtolower((string) $v);
        if (preg_match('/[-\x{2212}]\s*\d/u', $s)) {
            return null;
        }
        $unit = fn (string $pattern) => preg_match_all('/(\d+(?:[.,]\d+)?)\s*' . $pattern . '/u', $s, $m)
            ? array_map(fn ($n) => (float) str_replace(',', '.', $n), $m[1])
            : [];
        $months = $unit('(?:m[eê]s|meses|months?)\b');
        $years = $unit('(?:anos?|years?)\b');

        if (count($months) > 1 || count($years) > 1) {
            return null;
        }
        if (count($months) === 1) {
            if (count($years) === 1 && abs($years[0] * 12 - $months[0]) > 0.5) {
                return null;
            }

            return $months[0] > 0 ? (int) round($months[0]) : null;
        }
        if (count($years) === 1) {
            return $years[0] > 0 ? (int) round($years[0] * 12) : null;
        }

        $n = self::parseNumber($s);

        return $n === null || $n <= 0 ? null : (int) round($n);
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

    /**
     * The map's "Duração" line in YEARS, whatever unit the cell happens to hold.
     *
     * The line is documented as years (SIM_EXPENSE_ROWS marks it `duration` →
     * years, and formatYears() above converts the FINE's `prazo_meses` into
     * years before writing it). But maps filled in by hand before the FINE
     * extraction existed carry MONTHS there — 480 for a 40-year loan — and the
     * Real Vida simulator was handed that number as years and rejected every
     * request with "Prazo (anos) máximo do empréstimo : 57" (validação #190).
     *
     * A unit written in the cell wins: «48 meses» is 4 years and «37 anos» is
     * 37 (LF-1163 review: «48 meses» used to come out as 48 years, because 48
     * is under the ceiling below). Only a bare number is guessed: no mortgage
     * runs for more years than the insurer's own ceiling, so a value above it
     * can only be a term in months: divide. Below it, the value is taken at
     * face value, in years.
     */
    public static function durationToYears($value, int $maxYears = 57): ?int
    {
        $n = self::parseNumber($value);
        if ($n === null || $n <= 0) {
            return null;
        }

        $text = is_string($value) ? $value : '';
        if (preg_match('/(?<!\p{L})m[eê]s(?:es)?(?!\p{L})/iu', $text)) {
            $n = $n / 12;
        } elseif (! preg_match('/(?<!\p{L})anos?(?!\p{L})/iu', $text) && $n > $maxYears) {
            $n = $n / 12;
        }

        return (int) round($n);
    }
}
