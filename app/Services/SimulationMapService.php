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
                        // escrito à mão pela GC.
                        'seguro_vida_fonte' => $m->seguro_vida_fonte,
                        'multirriscos' => $m->multirriscos,
                        'outras_obrigacoes' => $m->outras_obrigacoes,
                        'custos_operacao' => $m->custos_operacao,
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
        // Columns pre-filled from the process itself say nothing about whether
        // the GC actually used this scenario.
        $ignored = ['bank_name', 'valor_aquisicao', 'loan_amount', 'seguro_vida_fonte'];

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

        $fines = BankFine::where('proposal_id', $proposal->id)
            ->whereNotNull('bank_name')
            ->orderBy('id')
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
}
