<?php

namespace App\Services\Commissions;

use Illuminate\Support\Collection;

class CommissionSummary
{
    /**
     * LF-1393 — «recebe comissões» desligado no mês: o conversor grava sem
     * pagamento (líquido 0) e com a dívida = devoluções do mês.
     */
    public bool $payout_off = false;

    public function __construct(
        public int $month,
        public int $year,
        public float $total_api = 0.0,
        public float $gross_commission = 0.0,
        public float $retention_fund = 0.0,
        public float $net_amount = 0.0,
        public float $commission_refund_total = 0.0,
        public float $total_charged = 0.0,
        public float $cancellation_debt_created = 0.0,
        public float $cancellation_debt_deducted = 0.0,
        protected InsuranceCommissionDetail $personal = new InsuranceCommissionDetail(),
        protected InsuranceCommissionDetail $team = new InsuranceCommissionDetail(),
        protected InsuranceCommissionDetail $personalWallet = new InsuranceCommissionDetail(),
        protected InsuranceCommissionDetail $teamWallet = new InsuranceCommissionDetail(),
        protected FundingCommissionDetail $teamFunding = new FundingCommissionDetail(),
        protected FundingCommissionDetail $personalFunding = new FundingCommissionDetail(),
        protected TeamOverrideDetail $teamOverride = new TeamOverrideDetail(),
    ) {}

    public function getPersonal(): InsuranceCommissionDetail
    {
        return $this->personal;
    }

    public function setPersonal(InsuranceCommissionDetail $personal)
    {
        return $this->personal = $personal;
    }

    public function getTeam(): InsuranceCommissionDetail
    {
        return $this->team;
    }

    public function getPersonalWallet(): InsuranceCommissionDetail
    {
        return $this->personalWallet;
    }

    public function setPersonalWallet(InsuranceCommissionDetail $personalWallet)
    {
        return $this->personalWallet = $personalWallet;
    }

    public function getTeamWallet(): InsuranceCommissionDetail
    {
        return $this->teamWallet;
    }

    public function setTeamWallet(InsuranceCommissionDetail $teamWallet)
    {
        return $this->teamWallet = $teamWallet;
    }

    public function getPersonalFunding()
    {
        return $this->personalFunding;
    }

    public function setPersonalFunding(FundingCommissionDetail $personalFunding)
    {
        return $this->personalFunding = $personalFunding;
    }

    public function getTeamFunding()
    {
        return $this->teamFunding;
    }

    public function setTeamFunding(FundingCommissionDetail $teamFunding)
    {
        return $this->teamFunding = $teamFunding;
    }

    public function getTeamOverride(): TeamOverrideDetail
    {
        return $this->teamOverride;
    }

    public function setTeamOverride(TeamOverrideDetail $teamOverride): void
    {
        $this->teamOverride = $teamOverride;
    }
}

class FundingCommissionDetail
{
    protected Collection $fundings;
    public float $commission_receivable = 0.0;
    public float $royal_receivable = 0.0;
    public float $total_deed_amount = 0.0;

    public function __construct()
    {
        $this->fundings = collect();
    }

    public function addFunding($funding): void
    {
        $this->fundings->add($funding);
    }

    public function getFundings(): Collection
    {
        return $this->fundings;
    }

    public function isEmpty(): bool
    {
        return $this->fundings->isEmpty();
    }
};

class TeamOverrideDetail
{
    protected Collection $members;
    public float $rate = 0.0;

    public function __construct()
    {
        $this->members = collect();
    }

    public function addMember(array $member): void
    {
        $this->members->add($member);
    }

    public function getMembers(): Collection
    {
        return $this->members;
    }

    public function isEmpty(): bool
    {
        return $this->members->isEmpty();
    }
}

class InsuranceCommissionDetail
{
    protected Collection $active_policies;
    protected Collection $cancelled_policies;
    // Reversal ('R') rows: a first-year devolution that was previously clawed
    // back ('C') and is now credited back because the policy was reactivated.
    protected Collection $reversal_policies;

    public float $active_api = 0.0;
    public float $active_charged = 0.0;
    public float $commission_receivable = 0.0;
    public float $bonus_receivable = 0.0;
    public float $cancelled_api = 0.0;
    public float $cancelled_charged = 0.0;
    public float $commission_refund = 0.0;
    public float $bonus_refund = 0.0;
    // Positive mirrors of commission_refund / bonus_refund — added to gross.
    public float $commission_reversal = 0.0;
    public float $bonus_reversal = 0.0;

    public function __construct()
    {
        $this->active_policies = collect();
        $this->cancelled_policies = collect();
        $this->reversal_policies = collect();
    }

    public function addActivePolicy($policy): void
    {
        $this->active_policies->push($policy);
    }

    public function nrActivePolicies(): int
    {
        return $this->active_policies->count();
    }

    public function addCancelledPolicy($policy): void
    {
        $this->cancelled_policies->push($policy);
    }

    public function nrCancelledPolicies(): int
    {
        return $this->cancelled_policies->count();
    }

    public function addReversalPolicy($policy): void
    {
        $this->reversal_policies->push($policy);
    }

    public function nrReversalPolicies(): int
    {
        return $this->reversal_policies->count();
    }

    public function getActivePolicies(): Collection
    {
        return $this->active_policies;
    }

    public function getCancelledPolicies(): Collection
    {
        return $this->cancelled_policies;
    }

    /**
     * LF-1393 — tira as devoluções que $drop aceita e desconta o seu valor de
     * commission_refund. Devolve o total tirado.
     */
    public function dropCancelledPolicies(callable $drop): float
    {
        $removed = 0.0;
        $this->cancelled_policies = $this->cancelled_policies->reject(function ($line) use ($drop, &$removed) {
            if ($drop($line)) {
                $removed += (float) ($line['total_commission'] ?? 0);
                return true;
            }
            return false;
        })->values();
        $removed = round($removed, 2);
        $this->commission_refund = round(max(0.0, $this->commission_refund - $removed), 2);

        return $removed;
    }

    public function getReversalPolicies(): Collection
    {
        return $this->reversal_policies;
    }

    public function isEmpty(): bool
    {
        return $this->nrActivePolicies() === 0 &&
            $this->nrCancelledPolicies() === 0 &&
            $this->nrReversalPolicies() === 0;
    }
}
