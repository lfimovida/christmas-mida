<?php

namespace App\Services;

use App\Models\BankFine;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Support\BankNameMatcher;
use App\Support\SimulationScenarioType;
use Illuminate\Support\Collection;

/**
 * The simulation-map scenarios projection, shared between the staff detail
 * page and the public bank-choice page (LF-100065) so both always render the
 * exact same data. One scenario = one tab of the map; each has its own ordered
 * set of banks (order = insertion order, the way the GC arranged the columns).
 *
 * Since LF-343 a scenario also carries a TYPE — one of the five rate scenarios
 * a FINE describes (taxa variável 6M/12M, mista, fixa, outros). Scenarios with
 * no type are the free "multiopções" scenarios of Transferência processes
 * (LF-303) and keep working exactly as before.
 *
 * Column semantics: "mensalidade" holds the "Valor do crédito"; "prestacao" is
 * the monthly instalment.
 */
class SimulationMapService
{
    /** @return array<int, array{index:int, name:?string, type:?string, type_label:?string, loan_amount:?string, banks:array}> */
    public static function scenariosFor(Proposal $proposal): array
    {
        return FundingSimulationMap::where('proposal_id', $proposal->id)
            ->orderBy('scenario_index')
            ->orderBy('id')
            ->get()
            ->groupBy('scenario_index')
            ->map(function ($rows, $idx) {
                $first = $rows->first();
                return [
                    'index' => (int) $idx,
                    'name' => $first->scenario_name,
                    'type' => $first->scenario_type,
                    // LF-1467: identidade de um cenário EXTRA do mesmo tipo (NULL
                    // = o cenário de sempre). Estável: o nome edita-se e a posição
                    // muda quando se apaga um separador.
                    'key' => $first->scenario_key,
                    // O rótulo que o cliente, o relatório e a Mida mostram. Um
                    // cenário extra com nome mostra o NOME («Taxa mista 2»); os
                    // outros, o tipo, como sempre.
                    'type_label' => self::scenarioDisplayLabel($first),
                    'loan_amount' => $first->loan_amount,
                    // LF-1150: IMT + Imposto do Selo do CENÁRIO. Gravado igual em
                    // todas as linhas (o mapa não tem tabela de cenários), mas
                    // lido da primeira linha que o traga — um mapa gravado antes
                    // do LF-1150 não o tem em lado nenhum e devolve null, que é
                    // "sem valor comum": cada coluna continua a valer o seu.
                    'impostos_escritura_comum' => $rows
                        ->map(fn ($m) => $m->impostos_escritura_comum)
                        ->first(fn ($v) => $v !== null && trim((string) $v) !== ''),
                    'banks' => $rows->map(fn ($m) => [
                        'bank_name' => $m->bank_name,
                        // LF-100233 — qual BankFine preencheu esta coluna, se
                        // alguma (nunca uma FK: ver a migração). O
                        // FineReportWriter usa-o para excluir um banco cuja FINE
                        // foi entretanto apagada.
                        'source_bank_fine_id' => $m->source_bank_fine_id,
                        // "Valor do empréstimo" por banco (loan_amount da linha).
                        'loan_amount' => $m->loan_amount,
                        'valor_aquisicao' => $m->valor_aquisicao,
                        'valor_credito' => $m->mensalidade,
                        'prestacao' => $m->prestacao,
                        'duracao' => $m->duracao,
                        'seguro_vida' => $m->seguro_vida,
                        // Proveniência do seguro de vida: nunca vem da FINE do
                        // banco (linha 340) — ou é do nosso simulador, ou foi
                        // escrito à mão pela GC. O FineReportWriter (LF-100091)
                        // lê esta chave para saber se o valor é confirmado.
                        'seguro_vida_fonte' => $m->seguro_vida_fonte,
                        'multirriscos' => $m->multirriscos,
                        'outras_obrigacoes' => $m->outras_obrigacoes,
                        'custos_operacao' => $m->custos_operacao,
                        // IMT + Imposto do Selo numa linha própria: não dependem
                        // do banco, e somados à escritura escondiam a diferença
                        // entre colunas, que é o que o mapa serve para mostrar.
                        // Valor EFETIVO da coluna (o comum do cenário, ou o
                        // próprio quando a coluna diverge — LF-1150): quem lê o
                        // mapa (PDF, página do cliente, FineReportWriter) lê esta
                        // chave e não precisa de saber da regra.
                        'impostos_escritura' => $m->impostos_escritura,
                        // Metadado do editor, não um valor: esta coluna deixou de
                        // seguir o valor comum do cenário.
                        'impostos_escritura_proprio' => (bool) $m->impostos_escritura_proprio,
                        // LF-1163: proveniência da célula ('calculado_lf' = o
                        // nosso cálculo de IMT + Selo). Metadado, não um valor.
                        'impostos_escritura_fonte' => $m->impostos_escritura_fonte,
                        // Total das despesas RECORRENTES mensais (prestação +
                        // seguro de vida + multirriscos), gravado em "mensal"
                        // (Detail.jsx = simTotalValue(...,"mensal")). É o número
                        // recorrente correto; os custos únicos da escritura
                        // (outras_obrigacoes/custos_operacao) NÃO entram aqui.
                        // O FineReportWriter usa-o como total autoritativo.
                        'despesas_totais' => $m->despesas_totais,
                        'spread' => $m->spread,
                        'euribor' => $m->euribor,
                        // Estrutura da taxa em texto — substitui a projeção de
                        // prestação futura em taxa variável (decisão D2).
                        'estrutura_taxa' => $m->estrutura_taxa,
                    ])->values()->all(),
                ];
            })->values()->all();
    }

    /**
     * LF-1163 — a célula de impostos de escritura traz o NOSSO cálculo (IMT +
     * Selo a partir da aquisição, do empréstimo e da duração da coluna)? Então
     * deriva de valores herdados do processo e não é uma oferta do banco: não
     * faz de um cenário ou de uma coluna vazios um cenário/coluna com valores.
     * Espelha simCellCountsAsValue() em resources/js/lib/simulationMap.js.
     */
    private static function isCalculatedDeedTax(array $bank, string $key): bool
    {
        return $key === 'impostos_escritura'
            && ($bank['impostos_escritura_fonte'] ?? null) === CreditSimulatorService::DEED_TAXES_SOURCE;
    }

    /** LF-1467: o nome próprio de um cenário extra, senão o rótulo do tipo. */
    private static function scenarioDisplayLabel(FundingSimulationMap $row): ?string
    {
        $name = trim((string) $row->scenario_name);
        if ($row->scenario_key !== null && $row->scenario_key !== '' && $name !== '') {
            return $name;
        }

        return SimulationScenarioType::label($row->scenario_type);
    }

    /**
     * Whether a scenario carries any value at all. LF-1090: the PDF only shows
     * scenario chrome when the process really has more than one scenario filled
     * in — the rule is the number of FILLED scenarios, not the process type, so
     * it stays right both before and after LF-343.
     */
    public static function scenarioIsFilled(array $scenario): bool
    {
        // Columns pre-filled from the process itself, and provenance metadata,
        // say nothing about whether the GC actually used this scenario. This
        // list must stay in step with simScenarioIsFilled() in
        // resources/js/lib/simulationMap.js — the two decide the same question
        // on the two surfaces (server projection and editor/PDF).
        $ignored = [
            'bank_name',
            'valor_aquisicao',
            'loan_amount',
            'valor_credito',      // espelha loan_amount na coluna legada
            'seguro_vida_fonte',  // proveniência, não um valor
            'source_bank_fine_id', // proveniência (LF-100233), não um valor
            // LF-1150: dizer "esta coluna tem valor próprio" não é um valor —
            // o valor está em impostos_escritura, que já conta acima.
            'impostos_escritura_proprio',
            'impostos_escritura_fonte', // LF-1163: proveniência, não um valor
        ];

        foreach ($scenario['banks'] ?? [] as $bank) {
            foreach ($bank as $key => $value) {
                if (in_array($key, $ignored, true) || self::isCalculatedDeedTax($bank, $key)) {
                    continue;
                }
                if ($value !== null && trim((string) $value) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a scenario holds any value of its own, LEGACY columns included.
     *
     * Deliberately laxer than scenarioIsFilled(): that one answers a display
     * question ("is this worth calling a scenario?") and also ignores columns
     * the current editor cannot write, so the two surfaces agree. This one
     * answers a blocking question — may this go to the client? — where a map
     * filled before the columns changed (only the legacy "valor_credito") is a
     * real comparison that must stay sendable.
     *
     * What both ignore: the columns a scenario inherits from the process the
     * moment it is created (valor de aquisição / do empréstimo). A brand-new
     * empty tab carries those and nothing else, and that is precisely the
     * scenario the client must never receive.
     */
    public static function scenarioHasAnyValue(array $scenario): bool
    {
        $inherited = ['bank_name', 'seguro_vida_fonte', 'source_bank_fine_id', 'valor_aquisicao', 'loan_amount', 'impostos_escritura_proprio', 'impostos_escritura_fonte'];

        foreach ($scenario['banks'] ?? [] as $bank) {
            foreach ($bank as $key => $value) {
                if (in_array($key, $inherited, true) || self::isCalculatedDeedTax($bank, $key)) {
                    continue;
                }
                if ($value !== null && trim((string) $value) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The columns a bank's RECURRING monthly total is made of — the headline
     * comparison of the map ("Despesas Totais"). Mirrors SIM_TOTAL_KEYS in
     * resources/js/lib/simulationMap.js.
     */
    private const RECURRING_TOTAL_COLUMNS = ['prestacao', 'seguro_vida', 'multirriscos'];

    /**
     * Whether one bank column can carry a COMPARABLE total: every component of
     * the recurring monthly total is filled in.
     *
     * A blank cell is not a zero. The Seguro de Vida cell is deliberately left
     * empty when the Real Vida SOAP quote fails (ProcessManagementController
     * answers 422 and the GC fills it by hand), so a column missing it produced
     * a total that looked cheaper than the column next to it by exactly the
     * premium — 14.400€ on a 30-year loan — with nothing on the page saying so.
     *
     * A "0" typed by the GC IS a value ("this bank does not charge it") and
     * keeps the column comparable: that is the deliberate escape hatch for a
     * component that genuinely does not apply.
     */
    public static function bankColumnIsComparable(array $bank): bool
    {
        foreach (self::RECURRING_TOTAL_COLUMNS as $column) {
            if (! array_key_exists($column, $bank)) {
                return false;
            }
            if ($bank[$column] === null || trim((string) $bank[$column]) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * May this scenario go to the CLIENT?
     *
     * Two conditions, and the second is the one LF-100112 was missing:
     *  1. it carries a value of its own (scenarioHasAnyValue) — a blank tab, or
     *     one holding only what it inherited from the process, never goes out;
     *  2. at least ONE real bank column (the pseudo-bank "ATUAL" of a
     *     transferência is context, never an option) is COMPARABLE.
     *
     * Without (2) a scenario where a single cell had been typed — say only the
     * prestação — was published and the client was shown a bank-comparison
     * table whose headline totals were all 0,00€, on the page where the choice
     * of bank is legally recorded. A page that cannot compare anything is not a
     * comparison: the client sees "as simulações ainda não estão disponíveis"
     * and the GC completes the map, which is recoverable — an invented total is
     * not.
     */
    public static function scenarioIsPublishable(array $scenario): bool
    {
        if (! self::scenarioHasAnyValue($scenario)) {
            return false;
        }

        foreach ($scenario['banks'] ?? [] as $bank) {
            $name = trim((string) ($bank['bank_name'] ?? ''));
            if ($name === '' || BankNameMatcher::canonical($name) === BankNameMatcher::PSEUDO_BANK) {
                continue;
            }
            if (self::bankColumnIsComparable($bank)) {
                return true;
            }
        }

        return false;
    }

    /** How many scenarios of this proposal actually carry values. */
    public static function filledScenarioCount(array $scenarios): int
    {
        return count(array_filter($scenarios, fn ($s) => self::scenarioIsFilled($s)));
    }

    /**
     * FINE id per bank COLUMN of a scenario.
     *
     * The two sides spell bank names differently — a FINE is registered under
     * the bank contact's name ("Caixa Geral de Depósitos") while the map column
     * says "CGD" — so the match goes through BankNameMatcher instead of the
     * exact upper-case compare that silently dropped FINEs (LF-1092).
     *
     * Scenario-aware since LF-100181. A bank sends one FINE per rate scenario,
     * so each scenario of the map must offer the FINE of ITS scenario:
     *
     *  1. the bank's FINE whose `scenario_type` equals this scenario's type;
     *  2. failing that, the bank's FINE with NO scenario ("não identificado") —
     *     which is every FINE submitted before LF-100181, so existing processes
     *     and the free "multiopções" scenarios of LF-303 (type NULL) keep
     *     resolving exactly as they did;
     *  3. never another scenario's FINE. Handing the client the fixed-rate FINE
     *     under the variable-rate tab is worse than handing them none.
     *
     * "Most recent wins" (MED-1 of the #190 review) still applies, but WITHIN a
     * bucket: a bank reissuing its mixed-rate FINE replaces that offer only.
     *
     * @return array<string, int> map bank column name => bank_fine id
     */
    public static function finesForScenario(Proposal $proposal, ?array $scenario, ?Collection $fines = null): array
    {
        if (! $scenario) {
            return [];
        }

        // MED-1 (#190 review): a FINE mais RECENTE ganha. Um banco reemitir a
        // FINE corrigida (spread revisto, prazo corrigido) é rotina, e o cliente
        // tem de ver a oferta que está de pé, não a que foi substituída. Ordem
        // descendente + primeiro a entrar torna isso determinístico.
        $fines ??= BankFine::where('proposal_id', $proposal->id)
            ->whereNotNull('bank_name')
            // Nunca oferecer ao cliente uma FINE expurgada por retirada de
            // consentimento (LF-100183): o ficheiro já não existe.
            ->whereNull('purged_at')
            ->orderByDesc('id')
            ->get(['id', 'bank_name', 'scenario_type', 'scenario_key', 'offer_label']);

        // Two indexes, both "first seen wins" over an id-descending list, i.e.
        // most recent wins: the FINEs of THIS scenario, and the ones whose
        // scenario was never identified (the fallback).
        // LF-100380: an extra offer of a bank (offer_label) is its OWN column —
        // it is reached by that column's header, never by the bank's name, or
        // the CGD «aquisição» column would show the «aquisição + obras» FINE.
        $scenarioType = $scenario['type'] ?? null;
        // LF-1467: uma FINE de um cenário EXTRA só serve esse cenário (mesma
        // chave); e um cenário extra só aceita FINEs com a sua chave — as sem
        // tipo (anteriores) continuam a servir qualquer cenário sem chave.
        $scenarioKey = ($scenario['key'] ?? null) ?: null;
        // Uma chave que o mapa gravado já não tem (separador apagado e ainda não
        // gravado, ou estado antigo) não serve NENHUM separador: no base tomaria
        // o lugar de uma coluna cujos números não produziu. O próximo autosave
        // devolve-a ao base como oferta extra
        // (ProcessManagementController::returnFinesToBaseScenario).
        $liveKeys = FundingSimulationMap::where('proposal_id', $proposal->id)
            ->whereNotNull('scenario_key')->distinct()->pluck('scenario_key')->flip()->all();
        $keyOf = fn (BankFine $fine) => ! $fine->scenario_key
            ? null
            : (isset($liveKeys[$fine->scenario_key]) ? $fine->scenario_key : "\0orphan");
        $fits = fn (BankFine $fine) => $keyOf($fine) === $scenarioKey
            && ($fine->scenario_type === null
                || ($scenarioType !== null && $fine->scenario_type === $scenarioType));
        $exact = [];
        $untyped = [];
        $byId = [];
        // Banks (canonical) that have a live extra offer fitting this tab.
        $hasExtraOffer = [];
        foreach ($fines as $fine) {
            $byId[$fine->id] = $fine;
            // LF-1467: as FINEs de outro cenário (extra ou o de sempre) não
            // entram nos baldes deste.
            if ($keyOf($fine) !== $scenarioKey) {
                continue;
            }
            $isOffer = $fine->offer_label !== null && trim($fine->offer_label) !== '';
            if ($isOffer && $fits($fine)) {
                $hasExtraOffer[BankNameMatcher::canonical($fine->bank_name)] = true;
            }
            $key = $isOffer
                ? 'offer:' . BankNameMatcher::normalize($fine->offer_label)
                : BankNameMatcher::canonical($fine->bank_name);
            if ($key === '' || $key === 'offer:') {
                continue;
            }
            if ($fine->scenario_type === null) {
                $untyped[$key] ??= $fine->id;
            } elseif ($fits($fine)) {
                $exact[$key] ??= $fine->id;
            }
        }

        $out = [];
        foreach ($scenario['banks'] ?? [] as $bank) {
            $column = (string) ($bank['bank_name'] ?? '');
            $key = BankNameMatcher::canonical($column);
            if ($key === '' || $key === BankNameMatcher::PSEUDO_BANK) {
                continue;
            }
            $bare = self::isBareBankHeader($column);

            // LF-100380: a column that records WHICH FINE filled it (LF-100233)
            // shows that FINE when it is an extra offer — this is what keeps two
            // offers of the same bank apart. Only while that FINE is still of
            // this column's bank and of this tab's scenario. A recorded FINE that
            // is gone (deleted, purged) or was moved to another bank leaves a
            // header that is not just the bank («CGD – Obras», «CGD Habitação»)
            // without one: it may have been an extra offer, and by name it would
            // get the other offer's FINE (the Mida draft excludes it too). Every
            // other column resolves by name, as on main.
            $source = null;
            $sourceId = $bank['source_bank_fine_id'] ?? null;
            if ($sourceId !== null && $sourceId !== '') {
                $source = $byId[(int) $sourceId] ?? null;
                // Moved to another bank since: for this column, as good as gone.
                if ($source !== null && ! self::fineBelongsToColumn($source, $column)) {
                    $source = null;
                }
                if ($source === null && ! $bare) {
                    continue;
                }
                // Only an extra offer is pinned to its column: the bank's main
                // FINE keeps resolving by name, so «most recent wins» (MED-1)
                // still holds when the bank reissues it (revisão r5 R1 / r6 F1).
                if ($source !== null && $fits($source) && $source->offer_label !== null) {
                    $out[$column] = $source->id;
                    continue;
                }
            }

            // By name: an extra offer's FINE by the whole header. The bank's
            // main FINE answers a header that is just the bank, and — when the
            // bank has no extra offer in this tab — any header of that bank, as
            // before (hand-made «CGD/125.000» columns keep their FINE). With an
            // extra offer in play, «CGD – Terreno» is not the main column, and
            // the column of an extra offer recorded under another scenario
            // never takes the main one.
            $offerKey = 'offer:' . BankNameMatcher::normalize($column);
            $isExtraOffer = $source !== null && $source->offer_label !== null;
            // A column recorded with a live main FINE of its bank IS the main
            // column, whatever the GC renamed it to («CGD – Aquisição»): it
            // still resolves by name, so a reissued main FINE wins (revisão
            // r7 N1 / r8 F1).
            $isMainColumn = $source !== null && $fits($source);
            $mainAllowed = ! $isExtraOffer && ($bare || empty($hasExtraOffer[$key]) || $isMainColumn);
            $id = $exact[$offerKey] ?? $untyped[$offerKey]
                ?? ($mainAllowed ? ($exact[$key] ?? $untyped[$key] ?? null) : null);
            if ($id !== null) {
                $out[$column] = $id;
            }
        }

        return $out;
    }

    /** Provenance guard shared with the report: deleted/purged/moved sources are orphaned. */
    public static function hasLiveSourceFine(array $bank, Collection $liveFinesById): bool
    {
        $sourceId = $bank['source_bank_fine_id'] ?? null;
        if ($sourceId === null || $sourceId === '') {
            return true; // Legacy/manual column, without tracked provenance.
        }
        $source = $liveFinesById->get((int) $sourceId);

        return $source !== null && self::fineBelongsToColumn($source, (string) ($bank['bank_name'] ?? ''));
    }

    /**
     * LF-100380 — whether a FINE still belongs to a map column: the same bank
     * (canonically, or the header starting with the FINE's bank name — an
     * extra offer of a bank outside the alias table), or the column of its own
     * extra offer.
     */
    public static function fineBelongsToColumn(BankFine $fine, string $column): bool
    {
        if (BankNameMatcher::matches($fine->bank_name, $column)) {
            return true;
        }
        $norm = BankNameMatcher::normalize($column);
        if ($fine->offer_label !== null && BankNameMatcher::normalize($fine->offer_label) === $norm) {
            return true;
        }
        $bank = BankNameMatcher::normalize($fine->bank_name);

        return $bank !== '' && str_starts_with($norm, $bank . ' ');
    }

    /**
     * LF-100380 — the column header names ONLY the bank (the bank's main offer),
     * not an extra offer: an alias of a known bank («CGD», «Caixa Geral de
     * Depósitos»), or — for a bank outside the alias table — a header whose whole
     * name is its identity.
     */
    public static function isBareBankHeader(string $column): bool
    {
        $norm = BankNameMatcher::normalize($column);
        if ($norm === '') {
            return false;
        }
        if (isset(BankNameMatcher::lookup()[$norm])) {
            return true;
        }

        return BankNameMatcher::canonical($column) === mb_strtoupper($norm);
    }

    /**
     * The scenarios to surface to the client on the public bank-choice page
     * (LF-100112). EVERY scenario that may go to the client is returned — the
     * client sees them all and switches between them — each already carrying
     * its own FINE-per-bank map and a display label.
     *
     * Publication gate: scenarioIsPublishable(), NOT scenarioIsFilled(). The
     * display predicate ignores the legacy "valor_credito" column the current
     * editor no longer writes, so a map filled before the columns changed reads
     * as "empty" to it; gating the client page on it locked the client out of a
     * process the GC believed it had sent.
     *
     * scenarioIsPublishable() is scenarioHasAnyValue() PLUS the requirement
     * that at least one real bank column can produce a comparable total. Any
     * single non-inherited cell used to be enough, which let a tab carrying
     * only a prestação reach the client as a comparison table of 0,00€ totals.
     *
     * The GC stays in control of what is sent: it decides which scenarios to
     * fill and when to send the report. A blank tab (only the values inherited
     * from the process) still never reaches the client.
     *
     * LF-1090: a scenario is LABELLED only when more than one is publishable.
     * With a single publishable scenario there are no "scenarios" to name, so
     * the client page renders exactly as before (every `label` is null). The
     * count uses the same predicate as the filter, so selector and labels agree.
     *
     * @param  int|null  $sentIndex  the scenario_index the GC had active when
     *                               it sent the report (bank_choice_scenario_index).
     *                               Used only to pick the initially-selected tab;
     *                               it never hides the other scenarios.
     * @param  string|null  $sentFingerprint  the fingerprint of that scenario at
     *                               send time (bank_choice_scenario_fingerprint).
     *                               When present it must still match, or the sent
     *                               scenario counts as UNRESOLVED — see M2 below.
     * @return array{scenarios: array<int, array>, defaultPosition: int, sentResolved: bool}
     */
    public static function clientScenarios(Proposal $proposal, ?int $sentIndex = null, ?string $sentFingerprint = null): array
    {
        $filled = array_values(array_filter(
            self::scenariosFor($proposal),
            fn ($s) => self::scenarioIsPublishable($s)
        ));
        $multiple = count($filled) > 1;

        $scenarios = [];
        $defaultPosition = 0;
        // M2: scenario_index is an ARRAY POSITION, and the map is
        // delete-and-recreate on every autosave, so deleting a tab renumbers
        // everything below it. "Not resolved" therefore covers two cases: the
        // index is gone, and the index now holds a DIFFERENT scenario. Neither
        // may silently fall back to another tab — see BankChoiceController.
        $sentResolved = $sentIndex === null;
        foreach ($filled as $pos => $scenario) {
            if ($sentIndex !== null && $scenario['index'] === $sentIndex) {
                if ($sentFingerprint === null || self::fingerprintMatches($sentFingerprint, $scenario)) {
                    $defaultPosition = $pos;
                    $sentResolved = true;
                }
            }
            $scenarios[] = array_merge($scenario, [
                // LF-100233 — o id da FINE de origem é proveniência interna:
                // não segue para a página pública do cliente.
                'banks'       => array_map(
                    fn (array $bank) => array_diff_key($bank, ['source_bank_fine_id' => true]),
                    $scenario['banks'] ?? []
                ),
                // Só rotulamos o cenário quando há mais do que um publicável
                // (LF-1090) — um processo de cenário único não tem "cenários".
                'label'       => $multiple ? ($scenario['type_label'] ?? $scenario['name'] ?? null) : null,
                // LF-1467: o «Ver FINE» só numa coluna com números — uma coluna
                // vazia não é uma oferta (não é escolhível, o relatório e a Mida
                // ignoram-na), e a FINE por trás dela não sustenta nada que o
                // cliente veja (ex.: a FINE que voltou de um cenário apagado).
                'finesByBank' => self::finesWithValues($scenario, $fines = self::finesForScenario($proposal, $scenario)),
                // As colunas cujo banco JÁ enviou a FINE (com ou sem números): a
                // nota do total incompleto não diz «ainda não enviou» a quem enviou.
                'banksWithFine' => array_keys($fines),
            ]);
        }

        return ['scenarios' => $scenarios, 'defaultPosition' => $defaultPosition, 'sentResolved' => $sentResolved];
    }

    /** LF-1467: só as colunas com valores próprios (bankColumnHasValue) ficam com a FINE. */
    private static function finesWithValues(array $scenario, array $fines): array
    {
        $withValue = [];
        foreach ($scenario['banks'] ?? [] as $bank) {
            if (self::bankColumnHasValue($bank)) {
                $withValue[(string) ($bank['bank_name'] ?? '')] = true;
            }
        }

        return array_filter($fines, fn ($column) => isset($withValue[(string) $column]), ARRAY_FILTER_USE_KEY);
    }

    /** LF-100522: prefix of the fingerprint of a scenario with no rate type (hash of its name). */
    public const NAME_FINGERPRINT_PREFIX = 'name#';

    /**
     * A stable-enough identity for one scenario: its rate type, or its free
     * name when it has none (the "multiopções" scenarios of LF-303). Stored on
     * the proposal when the report is sent so the page can tell "the scenario
     * moved" from "a different scenario took its place".
     *
     * Not a hash of the numbers: the GC is allowed — and expected — to correct
     * the figures after sending; what must not change under the client's feet
     * is WHICH product the link points at.
     */
    public static function scenarioFingerprint(array $scenario): string
    {
        $type = trim((string) ($scenario['type'] ?? ''));
        if ($type !== '') {
            // LF-1467: dois cenários do mesmo tipo distinguem-se pela chave.
            $key = trim((string) ($scenario['key'] ?? ''));

            return 'type:' . $type . ($key !== '' ? '#' . $key : '');
        }

        // LF-100522: o nome do separador é texto livre e o GC pode pôr-lhe o
        // nome do cliente. A impressão fica guardada no processo, por isso o
        // nome nunca entra nela em claro — só o seu hash.
        return self::NAME_FINGERPRINT_PREFIX . hash('sha256', trim((string) ($scenario['name'] ?? '')));
    }

    /**
     * Whether a STORED fingerprint still names this scenario. Besides the
     * current form it accepts the legacy `name:<free name>` one, so links sent
     * before LF-100522 (and rows the migration has not reached yet) keep
     * resolving.
     */
    public static function fingerprintMatches(string $stored, array $scenario): bool
    {
        if ($stored === self::scenarioFingerprint($scenario)) {
            return true;
        }

        $type = trim((string) ($scenario['type'] ?? ''));

        return $type === '' && $stored === 'name:' . trim((string) ($scenario['name'] ?? ''));
    }

    /**
     * LF-1109 — which map tab holds the offer the client chose, for the GC's
     * highlight on the process detail.
     *
     * - no choice, or a choice recorded without a scenario (an old cached page)
     *   → index null, resolved: the map falls back to matching the bank name;
     * - the index is gone, or now holds a DIFFERENT scenario (the tabs were
     *   renumbered after the choice) → unresolved: no tab may claim the choice,
     *   the same fail-closed rule M2 applies to the sent scenario.
     *
     * @return array{index: int|null, unresolved: bool}
     */
    public static function chosenScenario(Proposal $proposal): array
    {
        $index = $proposal->bank_selected_scenario_index;
        if ($proposal->selected_bank_name === null || $index === null) {
            return ['index' => null, 'unresolved' => false];
        }

        $scenario = collect(self::scenariosFor($proposal))->firstWhere('index', (int) $index);
        $fingerprint = $proposal->bank_selected_scenario_fingerprint;
        if (! $scenario || ($fingerprint !== null && ! self::fingerprintMatches($fingerprint, $scenario))) {
            return ['index' => null, 'unresolved' => true];
        }

        return ['index' => (int) $index, 'unresolved' => false];
    }

    /**
     * Whether one bank COLUMN carries a comparison value of its own — the same
     * "any non-inherited value" test scenarioHasAnyValue() applies per scenario,
     * applied per bank. A column with only the process-inherited values (or
     * nothing) is not a real option the client can choose.
     */
    public static function bankColumnHasValue(array $bank): bool
    {
        $inherited = ['bank_name', 'seguro_vida_fonte', 'source_bank_fine_id', 'valor_aquisicao', 'loan_amount', 'impostos_escritura_proprio', 'impostos_escritura_fonte'];

        foreach ($bank as $key => $value) {
            if (in_array($key, $inherited, true) || self::isCalculatedDeedTax($bank, $key)) {
                continue;
            }
            if ($value !== null && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The bank columns of ONE scenario the client may legitimately pick,
     * upper-cased. Excludes the pseudo-bank (however it is spelled — matched
     * canonically, so "ATUAL." or "atual" are caught, not just the exact
     * string), any value-less column (a bank with no comparison numbers is
     * shown for context but is not an option — LF-303/HIGH review), and any
     * bank with no FINE submitted (LF-100234) — the client's warning note
     * already names these banks; the client must not be able to confirm one
     * of them anyway. Relies on `$scenario['finesByBank']`, already populated
     * by clientScenarios() for every scenario this is called with.
     *
     * @return array<int, string>
     */
    public static function selectableBanksInScenario(array $scenario): array
    {
        // finesByBank is keyed by the RAW bank_name column of this same
        // scenario (finesForScenario() never trims it). Compared trimmed and
        // upper-cased, never canonically: since LF-100380 two columns of the
        // same bank («CGD» and «CGD – Aquisição + obras») are two offers, each
        // with its own FINE, and a canonical compare let a column without a
        // FINE borrow the other one's. BankChoice.jsx (bankHasFine) uses the
        // same comparison, so the page and this check never disagree.
        $financed = [];
        foreach (array_keys($scenario['finesByBank'] ?? []) as $financedBank) {
            $financed[mb_strtoupper(trim((string) $financedBank))] = true;
        }
        $names = [];
        foreach ($scenario['banks'] ?? [] as $bank) {
            $raw = trim((string) ($bank['bank_name'] ?? ''));
            $canonical = BankNameMatcher::canonical($raw);
            if ($raw === '' || $canonical === BankNameMatcher::PSEUDO_BANK) {
                continue;
            }
            if (self::bankColumnHasValue($bank) && isset($financed[mb_strtoupper($raw)])) {
                $names[mb_strtoupper($raw)] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Every bank column the client may legitimately pick, upper-cased, across
     * ALL surfaced scenarios (LF-100112) — the union of selectableBanksInScenario().
     * Used as the fallback validation set when the client's page did not tell us
     * which scenario it was on (an old cached page); the normal path validates
     * against the chosen scenario alone.
     *
     * @return array<int, string>
     */
    public static function selectableBankNames(Proposal $proposal): array
    {
        $names = [];
        foreach (self::clientScenarios($proposal)['scenarios'] as $scenario) {
            foreach (self::selectableBanksInScenario($scenario) as $name) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }
}
