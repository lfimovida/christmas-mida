<?php

namespace App\Services\Commissions;

class CommissionSummary
{
    protected CommissionCollection $personal;
    protected CommissionCollection $team;

    public function __construct()
    {
        $this->personal = new CommissionCollection();
        $this->team     = new CommissionCollection();
    }

    public function getPersonal(): CommissionCollection
    {
        return $this->personal;
    }

    public function getTeam(): CommissionCollection
    {
        return $this->team;
    }

    public function setPersonal(CommissionCollection $personal)
    {
        $this->personal = $personal;
    }

    public function setTeam(CommissionCollection $team)
    {
        $this->team = $team;
    }
}

class CommissionCollection
{
    protected array $summaries = [];

    public function __construct()
    {
        $this->summaries['month'] = new CommissionDetail();
        $this->summaries['wallet'] = new CommissionDetail();
    }

    public function getDetail(string $type): CommissionDetail
    {
        if (!isset($this->summaries[$type])) {
            $this->summaries[$type] = new CommissionDetail();
        }
        return $this->summaries[$type];
    }
}

class CommissionDetail
{
    protected array $activePolicies = [];
    protected $totalAPI = 0;
    protected $commissionToReceiveFromAPI = 0;
    protected $totalAPICancelled = 0;
    protected $comissionToReturnFromAPI = 0;
    protected $rappelCommissionToReceive = 0;
    protected $rappelCommissionToReturn = 0;

    protected array $cancelledPolicies = [];

    public function __construct() {}


    public function addActivePolicy($policy)
    {
        $this->activePolicies[] = $policy;
    }

    public function addCancelledPolicy($policy)
    {
        $this->cancelledPolicies[] = $policy;
    }

    public function getActivePolicies()
    {
        return $this->activePolicies;
    }

    public function getCancelledPolicies()
    {
        return $this->cancelledPolicies;
    }

    public function getTotalAPI() {
        return $this->totalAPI;
    }

    public function getTotalCommissionToReceive() {
        return $this->commissionToReceiveFromAPI + $this->rappelCommissionToReceive;
    }

    public function getTotalCommissionToReturn() {
        return $this->comissionToReturnFromAPI +  $this->rappelCommissionToReturn;
    }

    public function addTotalAPI($totalAPI) {
        $this->totalAPI = $totalAPI;
    }

    public function addCommissionToReceiveFromAPI($commissionToReceiveFromAPI) {
        $this->commissionToReceiveFromAPI = $commissionToReceiveFromAPI;
    }

    public function addTotalAPICancelled($totalAPICancelled) {
        $this->totalAPICancelled = $totalAPICancelled;
    }

    public function addRappelCommissionToReceive($rappelCommissionToReceive) {
        $this->rappelCommissionToReceive = $rappelCommissionToReceive;
    }

    public function addComissionToReturnFromAPI($comissionToReturnFromAPI) {
        $this->comissionToReturnFromAPI = $comissionToReturnFromAPI;
    }

    public function addRappelCommissionToReturn($rappelCommissionToReturn) {
        $this->rappelCommissionToReturn = $rappelCommissionToReturn;
    }
}
