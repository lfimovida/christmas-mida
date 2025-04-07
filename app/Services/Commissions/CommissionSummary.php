<?php

namespace App\Services\Commissions;

use Illuminate\Support\Collection;

class CommissionSummary
{
    public function __construct(
        public int $month,
        public int $year,
        public float $total_api = 0.0,
        public float $gross_commission = 0.0,
        public float $retention_fund = 0.0,
        public float $net_amount = 0.0,
        public float $commission_refund_total = 0.0,
        public float $total_charged = 0.0,
        protected CommissionDetail $personal = new CommissionDetail(),
        protected CommissionDetail $team = new CommissionDetail(),
        protected CommissionDetail $personalWallet = new CommissionDetail(),
        protected CommissionDetail $teamWallet = new CommissionDetail(),
    ) {}

    public function getPersonal(): CommissionDetail
    {
        return $this->personal;
    }

    public function setPersonal(CommissionDetail $personal)
    {
        return $this->personal = $personal;
    }

    public function getTeam(): CommissionDetail
    {
        return $this->team;
    }

    public function getPersonalWallet(): CommissionDetail
    {
        return $this->personalWallet;
    }

    public function setPersonalWallet(CommissionDetail $personalWallet)
    {
        return $this->personalWallet = $personalWallet;
    }

    public function getTeamWallet(): CommissionDetail
    {
        return $this->teamWallet;
    }

    public function setTeamWallet(CommissionDetail $teamWallet)
    {
        return $this->teamWallet = $teamWallet;
    }
}

class CommissionDetail
{
    protected Collection $active_policies;
    protected Collection $cancelled_policies;

    public float $active_api = 0.0;
    public float $active_charged = 0.0;
    public float $commission_receivable = 0.0;
    public float $bonus_receivable = 0.0;
    public float $cancelled_api = 0.0;
    public float $cancelled_charged = 0.0;
    public float $commission_refund = 0.0;
    public float $bonus_refund = 0.0;

    public function __construct()
    {
        $this->active_policies = collect();
        $this->cancelled_policies = collect();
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

    public function getActivePolicies(): Collection
    {
        return $this->active_policies;
    }

    public function getCancelledPolicies(): Collection
    {
        return $this->cancelled_policies;
    }

    public function isEmpty(): bool
    {
        return $this->nrActivePolicies() === 0 &&
            $this->nrCancelledPolicies() === 0;
    }
}
