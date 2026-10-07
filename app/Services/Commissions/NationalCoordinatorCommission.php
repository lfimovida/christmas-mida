<?php

namespace App\Services\Commissions;

use App\Models\CommissionPolicy;
use App\Models\Policy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Coordenador Nacional (LF-1470).
 *
 * A comissão de rede do coordenador nacional não é a da subárvore de
 * supervisão (em produção os coordenadores não têm subordinados: a árvore
 * estava vazia e a taxa das Definições nunca se aplicava a nada). A base é a
 * produção da EMPRESA INTEIRA no mês — todas as apólices iniciadas no mês, de
 * todos os utilizadores — SEM as apólices do próprio coordenador, que lhe são
 * pagas como agente (P). As taxas são as da categoria `global` do papel
 * NationalCoordinator (Admin → Definições de Comissões → «Coordenador
 * Nacional»), por tipo de seguro, base e complementar em separado.
 *
 * As linhas de rede vão para o balde de equipa (tipo `T`): extrato, PDF,
 * exportações e totais já leem `T` como «Comissões Equipa».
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

    /**
     * Apólices da empresa iniciadas no mês e ativas no fim do mês, sem as do
     * próprio coordenador. Mesmo filtro da produção do consultor (reativadas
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
            ->with(['insuranceType', 'paymentSplitting'])
            ->orderBy('start_date')->orderBy('id')
            ->get();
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

    private function excludeOwnPolicies($query): void
    {
        $query->where(function ($q) {
            $q->whereNull('user_id')->orWhere('user_id', '!=', $this->user->id);
        });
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
     * recibos RVS, taxa em vigor na data de início). Só se devolve o que foi
     * pago: a apólice tem de ter uma linha de rede ativa (T/A, não excluída)
     * num mês anterior deste coordenador, e ainda nenhuma devolução (T/C).
     * Sem isto, a primeira anulação de uma apólice de agosto (mês em que o
     * coordenador nada recebeu) seria descontada.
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
            if (! $policy->insuranceType || ! $this->wasPaidOnNetwork($policy)) {
                continue;
            }

            $cancelDate = \Carbon\Carbon::parse($policy->cancel_date);
            $rates = $this->getCommissionRatesForPolicy($policy, \Carbon\Carbon::parse($policy->start_date));
            $monthsCompleted = self::monthsCompletedForCancellation($policy, $this->date);
            $monthsRemaining = max(0, 12 - $monthsCompleted);
            $factor = $monthsRemaining / 12;
            $apiAt = $policy->apiAt($cancelDate);
            $toReturn = $policy->getTotalCommissionToReturnAt($cancelDate, $rates['base'], $rates['complementary'], $monthsRemaining);

            $team->addCancelledPolicy([
                'policy' => $policy,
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

    private function wasPaidOnNetwork(Policy $policy): bool
    {
        $prior = fn ($q) => $q->where(function ($w) {
            $w->where('year', '<', $this->year)
                ->orWhere(fn ($w2) => $w2->where('year', $this->year)->where('month', '<', $this->month));
        });

        $rows = CommissionPolicy::where('user_id', $this->user->id)
            ->where('policy_number', $policy->number)
            ->where('type', 'T')
            ->whereNull('excluded_at')
            ->whereHas('commission', $prior)
            ->pluck('status');

        return $rows->contains('A') && ! $rows->contains('C');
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
