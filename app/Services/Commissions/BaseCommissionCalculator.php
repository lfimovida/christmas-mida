<?php

namespace App\Services\Commissions;

use App\Models\Policy;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

abstract class BaseCommissionCalculator implements CommissionInterface
{
    protected User $user;
    protected int $month;
    protected int $year;
    protected Carbon $date;
    protected CommissionSummary $commissionsSummary;

    public function __construct(User $user, int $month, int $year)
    {
        $this->user = $user;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
    }

    abstract protected function getCommissionRole(): string;

    protected function getCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.insurances.global_commissions." . $this->getCommissionRole());
        $commissionRates = $configFile ?? [];

        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
        ];
    }

    protected function computeInsuranceAmount($userCommissionSummary, $isCancelled = false)
    {
        $totalCommission = 0;
        $totalAPI = 0;
        $totalCharged = 0;

        $teamMonth = $this->commissionsSummary->getTeam();
        $method = $isCancelled ? 'getCancelledPolicies' : 'getActivePolicies';

        foreach (['getPersonal', 'getTeam'] as $getter) {
            $policiesObj = $userCommissionSummary->$getter()->$method();
            foreach ($policiesObj as $policyObj) {
                $policy = $policyObj['policy'];
                $policyAPI = $policy->totalApi();
                $commissionRates = $this->getCommissionRatesForPolicy($policy);

                $commission = $isCancelled
                    ? $policy->getTotalCommissionToReturn($commissionRates['base'], $commissionRates['complementary'], 12)
                    : $policy->getTotalCommission($commissionRates['base'], $commissionRates['complementary']);

                $policySummary = [
                    'policy' => $policy,
                    'total_api' => $policyAPI,
                    'total_commission' => $commission,
                    'charged_base_ammount' => $policy->getChargedBaseAmount(),
                    'base_api' => floatval($policy->base_api),
                    'base_rate' => $commissionRates['base'],
                    'base_commission' => $policy->getBaseCommission($commissionRates['base']),
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmount(),
                    'complementary_api' => floatval($policy->complementary_api),
                    'complementary_rate' => $commissionRates['complementary'],
                    'complementary_commission' => $policy->getComplementaryCommission($commissionRates['complementary']),
                ];

                if ($isCancelled) {
                    $teamMonth->addCancelledPolicy($policySummary);
                } else {
                    $teamMonth->addActivePolicy($policySummary);
                }

                $totalAPI += $policyAPI;
                $totalCommission += $commission;
                $totalCharged += $policy->getTotalChargedAmount();
            }
        }

        return [$totalAPI, $totalCommission, $totalCharged];
    }

    public function computeFundingAmount($userCommissionSummary) {

        $percentageToReceive = config("commissions.fundings.global_commissions." . $this->getCommissionRole());

        $teamFunding = $this->commissionsSummary->getTeamFunding();
        $totalUserDeedAmount = 0.;
        $totalUserCommissionToReceive = 0.;


        foreach (['getPersonalFunding', 'getTeamFunding'] as $getter) {
            $fundingsObj = $userCommissionSummary->$getter()->getFundings();
            foreach($fundingsObj as $fundingObj) {
                $funding = $fundingObj['funding'];
                $commissionForFunding = $funding->deed_amount * $percentageToReceive;

                $totalUserDeedAmount += $funding->deed_amount;
                $totalUserCommissionToReceive += $commissionForFunding;

                $fundingSummary = [
                    'funding' => $funding,
                    'commission_rate' => $percentageToReceive,
                    'commission' => $commissionForFunding,
                ];
                $teamFunding->addFunding($fundingSummary);
            }
        }

        return [$totalUserDeedAmount, $totalUserCommissionToReceive];

    }

    public function calculate()
    {
        $totalAPI = 0.;
        $totalActiveCharged = 0.;
        $totalCommissionToReceive = 0.;
        $totalAPICancelled = 0.;
        $totalCommissionToReturn = 0.;
        $totalCancelledCharged = 0.;

        $totalDeedAmount = 0.;
        $totalCommissionToReceiveFromFundings = 0.;

        foreach ($this->user->subordinates()->get() as $subordinate) {
            $role = $subordinate->getRoleNames()->first();
            $commissionClasses = GenericCommissionMethods::getCommissionClasses();
            $commissionCalculator = new $commissionClasses[$role]($subordinate, $this->month, $this->year);
            $userCommissionSummary = $commissionCalculator->calculate();

            [$totalAPIUser, $totalCommissionToReceiveUser, $totalActiveChargedUser] = $this->computeInsuranceAmount($userCommissionSummary, false);
            [$totalCancelledAPIUser, $totalCommissionToReturnUser, $totalCancelledChargedUser] = $this->computeInsuranceAmount($userCommissionSummary, true);



            $totalAPI += $totalAPIUser;
            $totalCommissionToReceive += $totalCommissionToReceiveUser;
            $totalActiveCharged += $totalActiveChargedUser;

            $totalAPICancelled += $totalCancelledAPIUser;
            $totalCommissionToReturn += $totalCommissionToReturnUser;
            $totalCancelledCharged += $totalCancelledChargedUser;

            if ($this->getCommissionRole() === 'JuniorDistrictDirector') {
                [$totalUserDeedAmount, $totalUserCommissionToReceive] = $this->computeFundingAmount($userCommissionSummary);
                $totalDeedAmount += $totalUserDeedAmount;
                $totalCommissionToReceiveFromFundings += $totalUserCommissionToReceive;
            }
        }

        $teamMonth = $this->commissionsSummary->getTeam();
        $teamMonth->active_api = $totalAPI;
        $teamMonth->active_charged = $totalActiveCharged;
        $teamMonth->commission_receivable = $totalCommissionToReceive;

        $teamMonth->cancelled_api = $totalAPICancelled;
        $teamMonth->cancelled_charged = $totalCancelledCharged;
        $teamMonth->commission_refund = $totalCommissionToReturn;

        $teamFunding = $this->commissionsSummary->getTeamFunding();
        $teamFunding->commission_receivable = $totalCommissionToReceiveFromFundings;
        $teamFunding->total_deed_amount = $totalDeedAmount;

        $grossCommission = $totalCommissionToReceive - $totalCommissionToReturn+ $teamFunding->commission_receivable;

        $this->commissionsSummary->total_api = $totalAPI;
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = $teamMonth->commission_refund;
        $this->commissionsSummary->total_charged = $teamMonth->active_charged - $teamMonth->cancelled_charged;
        Log::info("Comissão bruta: {$grossCommission}");

        if ($grossCommission >= 0) {
            $retentionFundCommission = $grossCommission * config("commissions.retention_fund_percentage");
            $finalCommission = $grossCommission - $retentionFundCommission;
            Log::info("Fundo de retenção (5%): {$retentionFundCommission}");
            Log::info("Comissão final do mês: {$finalCommission}");
            $this->commissionsSummary->retention_fund = $retentionFundCommission;

            if ($finalCommission <= 0.0) {
                $this->commissionsSummary->net_amount = $grossCommission;
            } else {
                $this->commissionsSummary->net_amount = $finalCommission;
            }
        } else {
            Log::info("Comissão final do mês (a devolver): {$grossCommission}");
            $this->commissionsSummary->net_amount = $grossCommission;
        }
        return $this->commissionsSummary;
    }
}
