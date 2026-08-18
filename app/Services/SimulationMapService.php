<?php

namespace App\Services;

use App\Models\FundingSimulationMap;
use App\Models\Proposal;

/**
 * The simulation-map scenarios projection, shared between the staff detail
 * page and the public bank-choice page (LF-100065) so both always render the
 * exact same data. One scenario = the GC's "multiopções" tab; each has its own
 * loan amount and ordered set of banks (order = insertion order, the way the
 * GC arranged the columns). Column semantics: "mensalidade" holds the "Valor
 * do crédito"; "prestacao" is the monthly instalment.
 */
class SimulationMapService
{
    /** @return array<int, array{index:int, name:?string, loan_amount:?string, banks:array}> */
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
                        'multirriscos' => $m->multirriscos,
                        'outras_obrigacoes' => $m->outras_obrigacoes,
                        'custos_operacao' => $m->custos_operacao,
                        'spread' => $m->spread,
                        'euribor' => $m->euribor,
                    ])->values()->all(),
                ];
            })->values()->all();
    }
}
