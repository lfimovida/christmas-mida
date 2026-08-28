<?php

namespace App\Services;

use App\Models\BankFine;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Support\BankNameMatcher;
use App\Support\SimulationScenarioType;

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
                    'type_label' => SimulationScenarioType::label($first->scenario_type),
                    'loan_amount' => $first->loan_amount,
                    'banks' => $rows->map(fn ($m) => [
                        'bank_name' => $m->bank_name,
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
                        'impostos_escritura' => $m->impostos_escritura,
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
        ];

        foreach ($scenario['banks'] ?? [] as $bank) {
            foreach ($bank as $key => $value) {
                if (in_array($key, $ignored, true)) {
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
        $inherited = ['bank_name', 'seguro_vida_fonte', 'valor_aquisicao', 'loan_amount'];

        foreach ($scenario['banks'] ?? [] as $bank) {
            foreach ($bank as $key => $value) {
                if (in_array($key, $inherited, true)) {
                    continue;
                }
                if ($value !== null && trim((string) $value) !== '') {
                    return true;
                }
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
     * @return array<string, int> map bank column name => bank_fine id
     */
    public static function finesForScenario(Proposal $proposal, ?array $scenario): array
    {
        if (! $scenario) {
            return [];
        }

        // MED-1 (#190 review): a FINE mais RECENTE ganha. Um banco reemitir a
        // FINE corrigida (spread revisto, prazo corrigido) é rotina, e o cliente
        // tem de ver a oferta que está de pé, não a que foi substituída. Ordem
        // descendente + primeiro a entrar torna isso determinístico.
        $fines = BankFine::where('proposal_id', $proposal->id)
            ->whereNotNull('bank_name')
            ->orderByDesc('id')
            ->get(['id', 'bank_name']);

        $byCanonical = [];
        foreach ($fines as $fine) {
            $key = BankNameMatcher::canonical($fine->bank_name);
            if ($key !== '' && ! isset($byCanonical[$key])) {
                $byCanonical[$key] = $fine->id;
            }
        }

        $out = [];
        foreach ($scenario['banks'] ?? [] as $bank) {
            $column = (string) ($bank['bank_name'] ?? '');
            $key = BankNameMatcher::canonical($column);
            if ($key === '' || $key === BankNameMatcher::PSEUDO_BANK) {
                continue;
            }
            if (isset($byCanonical[$key])) {
                $out[$column] = $byCanonical[$key];
            }
        }

        return $out;
    }

    /**
     * The scenarios to surface to the client on the public bank-choice page
     * (LF-100112). EVERY scenario that may go to the client is returned — the
     * client sees them all and switches between them — each already carrying
     * its own FINE-per-bank map and a display label.
     *
     * Publication gate: scenarioHasAnyValue(), NOT scenarioIsFilled(). The two
     * predicates answer different questions (see their docblocks). The display
     * one ignores the legacy "valor_credito" column the current editor no
     * longer writes, so a map filled before the columns changed reads as
     * "empty" to it. But #190's send gate lets exactly that map be SENT, so
     * gating the client page on scenarioIsFilled() locked the client out of a
     * process the GC believed it had sent. The client page must use the SAME
     * "may this go to the client?" predicate the send gate uses — otherwise the
     * two disagree and the email points at a page that shows nothing.
     *
     * The GC stays in control of what is sent: it decides which scenarios to
     * fill and when to send the report. A blank tab (only the values inherited
     * from the process) still never reaches the client — scenarioHasAnyValue()
     * excludes it.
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
     * @return array{scenarios: array<int, array>, defaultPosition: int}
     */
    public static function clientScenarios(Proposal $proposal, ?int $sentIndex = null): array
    {
        $filled = array_values(array_filter(
            self::scenariosFor($proposal),
            fn ($s) => self::scenarioHasAnyValue($s)
        ));
        $multiple = count($filled) > 1;

        $scenarios = [];
        $defaultPosition = 0;
        foreach ($filled as $pos => $scenario) {
            if ($sentIndex !== null && $scenario['index'] === $sentIndex) {
                $defaultPosition = $pos;
            }
            $scenarios[] = array_merge($scenario, [
                // Só rotulamos o cenário quando há mais do que um publicável
                // (LF-1090) — um processo de cenário único não tem "cenários".
                'label'       => $multiple ? ($scenario['type_label'] ?? $scenario['name'] ?? null) : null,
                'finesByBank' => self::finesForScenario($proposal, $scenario),
            ]);
        }

        return ['scenarios' => $scenarios, 'defaultPosition' => $defaultPosition];
    }

    /**
     * Whether one bank COLUMN carries a comparison value of its own — the same
     * "any non-inherited value" test scenarioHasAnyValue() applies per scenario,
     * applied per bank. A column with only the process-inherited values (or
     * nothing) is not a real option the client can choose.
     */
    public static function bankColumnHasValue(array $bank): bool
    {
        $inherited = ['bank_name', 'seguro_vida_fonte', 'valor_aquisicao', 'loan_amount'];

        foreach ($bank as $key => $value) {
            if (in_array($key, $inherited, true)) {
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
     * string) and any value-less column (a bank with no comparison numbers is
     * shown for context but is not an option — LF-303/HIGH review).
     *
     * @return array<int, string>
     */
    public static function selectableBanksInScenario(array $scenario): array
    {
        $names = [];
        foreach ($scenario['banks'] ?? [] as $bank) {
            $raw = trim((string) ($bank['bank_name'] ?? ''));
            if ($raw === '' || BankNameMatcher::canonical($raw) === BankNameMatcher::PSEUDO_BANK) {
                continue;
            }
            if (self::bankColumnHasValue($bank)) {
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
