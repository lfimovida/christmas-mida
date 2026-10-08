<?php

namespace App\Services\Commissions;

use App\Models\CommissionPolicy;
use App\Models\Policy;
use App\Models\RoleHistory;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Coordenador Nacional (LF-1470).
 *
 * A comissão de rede do coordenador nacional não é a da subárvore de
 * supervisão (em produção os coordenadores não têm subordinados: a árvore
 * estava vazia e a taxa das Definições nunca se aplicava a nada). A base é a
 * produção da EMPRESA INTEIRA no mês — todas as apólices iniciadas no mês, de
 * todos os utilizadores — SEM as apólices do próprio coordenador, que lhe são
 * pagas como agente (P), e SEM as de qualquer outro utilizador que tenha sido
 * Coordenador Nacional nesse mês (LF-1475: os coordenadores não ganham uns
 * sobre os outros). As taxas são as da categoria `global` do papel
 * NationalCoordinator (Admin → Definições de Comissões → «Coordenador
 * Nacional»), por tipo de seguro, base e complementar em separado.
 *
 * As linhas de rede vão para o balde de equipa (tipo `T`): extrato, PDF,
 * exportações e totais já leem `T` como «Comissões Equipa». O NIF do tomador
 * fica EM BRANCO nessas linhas (RGPD): o coordenador não tem visibilidade
 * sobre os clientes da empresa inteira; o número da apólice, o tipo, a data
 * e os valores chegam para conferir o extrato.
 *
 * Quando um coordenador nacional aparece DENTRO da árvore de outro papel (um
 * supervisor que o tem como subordinado), o cálculo é o antigo: a rede da
 * empresa nunca sobe para o rollup de equipa de outra pessoa.
 */
class NationalCoordinatorCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'NationalCoordinator';
    }

    public function calculate()
    {
        // Chamado por um supervisor a percorrer a sua árvore: comportamento
        // anterior, sem a base da empresa (que contaria a dobrar acima dele).
        if (! empty($this->visitedUserIds)) {
            return parent::calculate();
        }

        $this->calculateWalletValue();
        $this->calculatePersonalProduction();
        $this->calculateNetworkProduction();

        return $this->computeTotalCommission();
    }

    /**
     * Produção própria, paga como agente (P): a mesma regra e as mesmas taxas
     * do consultor (`first_year`/Consultant), com estornos e reposições.
     * Não corre o ConsultantCommission::calculate() inteiro porque esse
     * verifica e grava o desbloqueio de carteira de consultor; a carteira do
     * coordenador continua a ser a da base (WP, como até aqui).
     */
    protected function calculatePersonalProduction(): void
    {
        $consultant = new ConsultantCommission($this->user, $this->month, $this->year);
        $this->commissionsSummary->setPersonal($consultant->personalProductionSummary());
    }

    /** 'AAAA-MM' => [ids dos Coordenadores Nacionais desse mês] (cache da instância). */
    private array $coordinatorIdsByMonth = [];

    /**
     * Apólices da empresa iniciadas no mês e ativas no fim do mês, sem as do
     * próprio coordenador nem as dos outros Coordenadores Nacionais do mês
     * (LF-1475). Mesmo filtro da produção do consultor (reativadas
     * não são produção nova; anuladas até ao fim do mês não pagam).
     */
    public function networkActivePolicies(): Collection
    {
        return Policy::query()
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where('is_reactivated', false)
            ->where(function ($q) {
                $q->whereNull('cancel_date')->orWhere('cancel_date', '>', $this->date);
            })
            ->tap(fn ($q) => $this->excludeOwnPolicies($q))
            ->tap(fn ($q) => $this->excludeCoordinatorPolicies($q, $this->date))
            ->with(['insuranceType', 'paymentSplitting'])
            ->orderBy('start_date')->orderBy('id')
            ->get();
    }

    /** Fim do mês da comissão (a data a que as taxas são lidas). */
    public function periodEnd(): \Carbon\Carbon
    {
        return $this->date->copy();
    }

    /** As apólices do próprio coordenador iniciadas no mês (ficam fora da base). */
    public function ownPoliciesInMonth(): Collection
    {
        return $this->user->policies()
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->with('insuranceType')
            ->orderBy('start_date')->orderBy('id')
            ->get();
    }

    /**
     * As apólices iniciadas no mês dos OUTROS Coordenadores Nacionais do mês
     * (ficam fora da base, LF-1475).
     */
    public function otherCoordinatorPoliciesInMonth(): Collection
    {
        $others = array_values(array_diff($this->coordinatorIdsInMonth($this->date), [$this->user->id]));

        return Policy::query()
            ->whereIn('user_id', $others)
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->with('insuranceType')
            ->orderBy('start_date')->orderBy('id')
            ->get();
    }

    private function excludeOwnPolicies($query): void
    {
        $query->where(function ($q) {
            $q->whereNull('user_id')->orWhere('user_id', '!=', $this->user->id);
        });
    }

    private function excludeCoordinatorPolicies($query, \Carbon\Carbon $month): void
    {
        $ids = $this->coordinatorIdsInMonth($month);
        if ($ids) {
            $query->where(function ($q) use ($ids) {
                $q->whereNull('user_id')->orWhereNotIn('user_id', $ids);
            });
        }
    }

    /**
     * Quem foi Coordenador Nacional em ALGUM dia do mês (LF-1475), pelo
     * role_history — a mesma fonte que escolhe o calculador no gerador. Um
     * utilizador sem nenhuma linha de role_history no mês conta pelo papel
     * atual (o mesmo recurso do gerador: roleAt() ?? papel atual).
     */
    public function coordinatorIdsInMonth(\Carbon\Carbon $month): array
    {
        $from = $month->copy()->startOfMonth()->toDateString();
        $to = $month->copy()->endOfMonth()->toDateString();
        $key = substr($from, 0, 7);

        return $this->coordinatorIdsByMonth[$key] ??= (function () use ($from, $to) {
            $inMonth = RoleHistory::query()
                ->where('start_date', '<=', $to)
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $from))
                ->get(['user_id', 'role_name']);

            $byHistory = $inMonth->where('role_name', 'NationalCoordinator')->pluck('user_id');
            $withoutHistory = User::whereHas('roles', fn ($q) => $q->where('name', 'NationalCoordinator'))
                ->whereNotIn('id', $inMonth->pluck('user_id')->unique()->all())
                ->pluck('id');

            return $byHistory->merge($withoutHistory)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        })();
    }

    /**
     * Linha de rede de uma apólice ativa: mesma forma que as linhas T do
     * rollup de equipa.
     */
    public function networkRowFor(Policy $policy): array
    {
        $rates = $this->getCommissionRatesForPolicy($policy);
        $apiAt = $policy->apiAt($this->date);

        return [
            'policy' => $policy,
            'nif' => '',
            'total_api' => $policy->totalApiAt($this->date),
            'total_commission' => $policy->getTotalCommissionAt($this->date, $rates['base'], $rates['complementary']),
            'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date),
            'base_api' => $apiAt['base_api'],
            'base_rate' => $rates['base'],
            'base_commission' => round($policy->getBaseCommissionAt($this->date, $rates['base']), 2),
            'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date),
            'complementary_api' => $apiAt['complementary_api'],
            'complementary_rate' => $rates['complementary'],
            'complementary_commission' => round($policy->getComplementaryCommissionAt($this->date, $rates['complementary']), 2),
            'months_paid' => 0,
        ];
    }

    /**
     * Só a base de rede (linhas T ativas e estornos), sem gravar nada — para a
     * pré-visualização `commissions:coordination-preview`.
     */
    public function networkSummary(): InsuranceCommissionDetail
    {
        $this->calculateNetworkProduction();

        return $this->commissionsSummary->getTeam();
    }

    protected function calculateNetworkProduction(): void
    {
        $team = $this->commissionsSummary->getTeam();

        foreach ($this->networkActivePolicies() as $policy) {
            if (! $policy->insuranceType) {
                Log::error("LF-1470: apólice {$policy->id} sem tipo de seguro — fora da base de coordenação.");
                continue;
            }
            $row = $this->networkRowFor($policy);
            $team->addActivePolicy($row);
            $team->active_api += $row['total_api'];
            $team->active_charged += $policy->getTotalChargedAmountAt($this->date);
            $team->commission_receivable += $row['total_commission'];
        }

        $this->calculateNetworkCancellations();
    }

    /**
     * Estornos da base de rede: a regra dos 12 meses do diretor de equipa
     * (anulação no ciclo deste mês, menos de 12 meses de vida, meses pagos dos
     * recibos RVS). Só se devolve o que foi pago: a apólice tem de ter uma
     * linha de rede ativa (T/A, não excluída) num mês anterior deste
     * coordenador, e ainda nenhuma devolução (T/C). Sem isto, a primeira
     * anulação de uma apólice de agosto (mês em que o coordenador nada
     * recebeu) seria descontada. A taxa do estorno é a que ficou gravada na
     * linha paga, não a das Definições à data de início: uma taxa tornada
     * efetiva mais tarde (commissions:set-rate) devolve o que realmente pagou.
     */
    protected function calculateNetworkCancellations(): void
    {
        $team = $this->commissionsSummary->getTeam();

        $policies = Policy::query()
            ->whereNotNull('cancel_date')
            ->where('cancellation_cycle_year', $this->date->year)
            ->where('cancellation_cycle_month', $this->date->month)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, cancel_date) + 1 < 13')
            ->tap(fn ($q) => $this->excludeOwnPolicies($q))
            ->with(['insuranceType', 'paymentSplitting'])
            ->orderBy('id')
            ->get();

        foreach ($policies as $policy) {
            if ($policy->user_id && $policy->start_date && in_array((int) $policy->user_id, $this->coordinatorIdsInMonth(\Carbon\Carbon::parse($policy->start_date)), true)) {
                continue;
            }
            $paid = $policy->insuranceType ? $this->paidNetworkRow($policy) : null;
            if (! $paid) {
                continue;
            }

            $cancelDate = \Carbon\Carbon::parse($policy->cancel_date);
            $rates = ['base' => (float) $paid->base_rate, 'complementary' => (float) $paid->complementary_rate];
            $monthsCompleted = self::monthsCompletedForCancellation($policy, $this->date);
            $monthsRemaining = max(0, 12 - $monthsCompleted);
            $factor = $monthsRemaining / 12;
            $apiAt = $policy->apiAt($cancelDate);
            $toReturn = $policy->getTotalCommissionToReturnAt($cancelDate, $rates['base'], $rates['complementary'], $monthsRemaining);

            $team->addCancelledPolicy([
                'policy' => $policy,
                'nif' => '',
                'total_api' => $policy->totalApiAt($cancelDate),
                'total_commission' => $toReturn,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($cancelDate),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $rates['base'],
                'base_commission' => round($apiAt['base_api'] * $rates['base'] * $factor, 2),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($cancelDate),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $rates['complementary'],
                'complementary_commission' => round($apiAt['complementary_api'] * $rates['complementary'] * $factor, 2),
                'months_paid' => $monthsCompleted,
            ]);
            $team->cancelled_api += $policy->totalApiAt($cancelDate);
            $team->cancelled_charged += $policy->getTotalChargedAmountAt($cancelDate);
            $team->commission_refund += $toReturn;
        }
    }

    /**
     * A linha de rede ativa (T/A, não excluída) que pagou esta apólice a este
     * coordenador num mês anterior, ou null se não pagou ou já foi devolvida
     * (T/C). As linhas guardam o número da apólice, não o id: procura-se pelo
     * número atual e por todos os que a apólice teve (policy_number_changes),
     * para que uma renumeração entre o pagamento e a anulação não salte o
     * estorno.
     */
    private function paidNetworkRow(Policy $policy): ?CommissionPolicy
    {
        $numbers = collect([$policy->number]);
        if ($policy->id) {
            $changes = DB::table('policy_number_changes')->where('policy_id', $policy->id)->get(['old_number', 'new_number']);
            $numbers = $numbers->merge($changes->pluck('old_number'))->merge($changes->pluck('new_number'));
        }
        $numbers = $numbers->filter()->unique()->values()->all();

        $prior = fn ($q) => $q->where(function ($w) {
            $w->where('year', '<', $this->year)
                ->orWhere(fn ($w2) => $w2->where('year', $this->year)->where('month', '<', $this->month));
        });

        $rows = CommissionPolicy::where('user_id', $this->user->id)
            ->whereIn('policy_number', $numbers)
            ->where('type', 'T')
            ->whereNull('excluded_at')
            ->whereHas('commission', $prior)
            ->orderByDesc('id')
            ->get();

        if ($rows->contains('status', 'C')) {
            return null;
        }

        return $rows->firstWhere('status', 'A');
    }

    protected function computeTotalCommission()
    {
        $personal = $this->commissionsSummary->getPersonal();
        $team = $this->commissionsSummary->getTeam();
        $wallet = $this->commissionsSummary->getPersonalWallet();

        $gross = round(
            $personal->commission_receivable - $personal->commission_refund - $personal->bonus_refund
            + $personal->commission_reversal + $personal->bonus_reversal
            + $team->commission_receivable - $team->commission_refund
            + ($wallet->commission_receivable ?? 0),
            2
        );

        $this->commissionsSummary->total_api = round($personal->active_api + $team->active_api, 2);
        $this->commissionsSummary->gross_commission = $gross;
        $this->commissionsSummary->commission_refund_total = round($personal->commission_refund + $team->commission_refund, 2);
        $this->commissionsSummary->total_charged = round(
            $personal->active_charged - $personal->cancelled_charged + $team->active_charged - $team->cancelled_charged,
            2
        );

        Log::info("Coordenador Nacional {$this->user->id}: rede {$team->nrActivePolicies()} apólices, a receber {$team->commission_receivable}, a devolver {$team->commission_refund}; bruto {$gross}");

        if ($gross >= 0) {
            $retention = self::computeRetentionFund($gross, $this->user->id, $this->month, $this->year, $this->date);
            $this->commissionsSummary->retention_fund = $retention;
            $final = round($gross - $retention, 2);
            $this->commissionsSummary->net_amount = $final <= 0.0 ? $gross : $final;
        } else {
            $this->commissionsSummary->net_amount = $gross;
        }

        return $this->commissionsSummary;
    }
}
