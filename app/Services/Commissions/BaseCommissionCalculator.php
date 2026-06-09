<?php

namespace App\Services\Commissions;

use App\Models\Commission;
use App\Models\CommissionSetting;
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

    /**
     * Compute the retention fund to withhold this month, honouring the
     * accumulated cap. Returns 0 when the user is already at or over the
     * cap; returns the partial amount when withholding the full 5% would
     * push the accumulated total past the cap.
     *
     * Note: excludes the current month's Commission row from the accumulated
     * sum (in case this is a regeneration) so we don't double-count.
     */
    public static function computeRetentionFund(float $grossCommission, int $userId, int $month, int $year, ?Carbon $date = null): float
    {
        if ($grossCommission <= 0) {
            return 0.0;
        }

        $cap = CommissionSetting::getRetentionFundCap($date);
        if ($cap <= 0) {
            // No cap configured — fall back to legacy unconditional 5%.
            return round($grossCommission * CommissionSetting::getRetentionPercentage($date), 2);
        }

        // Accumulated = historical opening (imported from Liliana's Saldos workbook)
        // + sum of retention_fund on prior commissions.
        $openingRetention = (float) (User::where('id', $userId)->value('opening_retention_fund') ?? 0);
        $priorRetention = (float) Commission::where('user_id', $userId)
            ->where(function ($q) use ($month, $year) {
                $q->where('year', '<', $year)
                  ->orWhere(function ($q2) use ($month, $year) {
                      $q2->where('year', $year)->where('month', '<', $month);
                  });
            })
            ->sum('retention_fund');
        $accumulated = $openingRetention + $priorRetention;

        $remaining = max(0.0, $cap - $accumulated);
        if ($remaining <= 0) {
            return 0.0;
        }

        $withThisMonth = round($grossCommission * CommissionSetting::getRetentionPercentage($date), 2);
        return (float) min($withThisMonth, round($remaining, 2));
    }

    /**
     * Constrain a fundings query to a commission month.
     *
     * Prefers the explicit commission_month/commission_year chosen by the financeira
     * when marking the credit as available for commission. For older fundings that
     * predate those columns (commission_month NULL), falls back to the legacy rule:
     * the month the proposal's status changed to "funding-deeded". Keeps existing
     * fundings behaving exactly as before while letting new ones pick their month.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\Relation|\Illuminate\Database\Eloquent\Builder  $query
     */
    public static function applyFundingMonthFilter($query, $deededStatus, int $year, int $month)
    {
        return $query->where(function ($q) use ($deededStatus, $year, $month) {
            $q->where(function ($explicit) use ($year, $month) {
                $explicit->where('commission_year', $year)
                    ->where('commission_month', $month);
            })->orWhere(function ($legacy) use ($deededStatus, $year, $month) {
                $legacy->whereNull('commission_month')
                    ->whereHas('proposal.proposalStatusHistory', function ($h) use ($deededStatus, $year, $month) {
                        $h->where('proposal_status_id', $deededStatus->id)
                            ->whereYear('created_at', $year)
                            ->whereMonth('created_at', $month);
                    });
            });
        });
    }

    public function __construct(User $user, int $month, int $year)
    {
        $this->user = $user;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
    }

    abstract protected function getCommissionRole(): string;

    protected function getCommissionRatesForPolicy(Policy $policy, ?Carbon $at = null)
    {
        // For cancellation refunds, callers pass $policy->start_date so the
        // historical rate that was actually paid is the same rate refunded.
        // Active production falls through to $this->date (current period).
        $date = $at ?? $this->date;
        $rates = CommissionSetting::getInsuranceRates('global', $this->getCommissionRole(), $policy->insuranceType->slug, $date);

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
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
                $policyDate = $isCancelled && $policy->cancel_date
                    ? \Carbon\Carbon::parse($policy->cancel_date)
                    : $this->date;
                $policyAPI = $policy->totalApiAt($policyDate);
                // For cancellations refund at the rate paid at sale time, not
                // the current rate — otherwise a mid-year rate change shifts
                // the clawback away from what was originally received.
                $rateDate = $isCancelled && $policy->start_date
                    ? \Carbon\Carbon::parse($policy->start_date)
                    : null;
                $commissionRates = $this->getCommissionRatesForPolicy($policy, $rateDate);
                $apiAt = $policy->apiAt($policyDate);

                $commission = $isCancelled
                    ? $policy->getTotalCommissionToReturnAt($policyDate, $commissionRates['base'], $commissionRates['complementary'], 12)
                    : $policy->getTotalCommissionAt($policyDate, $commissionRates['base'], $commissionRates['complementary']);

                $policySummary = [
                    'policy' => $policy,
                    'total_api' => $policyAPI,
                    'total_commission' => $commission,
                    'charged_base_ammount' => $policy->getChargedBaseAmountAt($policyDate),
                    'base_api' => $apiAt['base_api'],
                    'base_rate' => $commissionRates['base'],
                    'base_commission' => $policy->getBaseCommissionAt($policyDate, $commissionRates['base']),
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($policyDate),
                    'complementary_api' => $apiAt['complementary_api'],
                    'complementary_rate' => $commissionRates['complementary'],
                    'complementary_commission' => $policy->getComplementaryCommissionAt($policyDate, $commissionRates['complementary']),
                ];

                if ($isCancelled) {
                    $teamMonth->addCancelledPolicy($policySummary);
                } else {
                    $teamMonth->addActivePolicy($policySummary);
                }

                $totalAPI += $policyAPI;
                $totalCommission += $commission;
                $totalCharged += $policy->getTotalChargedAmountAt($policyDate);
            }
        }

        return [$totalAPI, $totalCommission, $totalCharged];
    }

    public function computeFundingAmount($userCommissionSummary) {

        $percentageToReceive = CommissionSetting::getFundingGlobalRate($this->getCommissionRole());

        $teamFunding = $this->commissionsSummary->getTeamFunding();
        $totalUserDeedAmount = 0.;
        $totalUserCommissionToReceive = 0.;


        foreach (['getPersonalFunding', 'getTeamFunding'] as $getter) {
            $fundingsObj = $userCommissionSummary->$getter()->getFundings();
            foreach($fundingsObj as $fundingObj) {
                $funding = $fundingObj['funding'];
                $commissionForFunding = round($funding->deed_amount * $percentageToReceive, 2);

                $totalUserDeedAmount += $funding->deed_amount;
                $totalUserCommissionToReceive = round($totalUserCommissionToReceive + $commissionForFunding, 2);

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

    /**
     * Calculate wallet for DDJ and higher roles.
     * Always shows wallet API value. If manually unlocked by CEO/FinancialDirector,
     * also calculates wallet commission using global rates.
     */
    protected function calculateWalletValue()
    {
        $allWalletPolicies = $this->user->policies()
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->with(['insuranceType', 'paymentSplitting'])
            ->get();

        $totalApi = $allWalletPolicies->sum(fn($p) => $p->totalApiAt($this->date));

        $personalWallet = $this->commissionsSummary->getPersonalWallet();
        $personalWallet->active_api = round($totalApi, 2);

        // If wallet is manually unlocked, calculate commission on renewal-month policies
        if ($this->user->wallet_unlocked || $this->user->wallet_force_unlocked) {
            $renewalPolicies = $allWalletPolicies->filter(function ($policy) {
                $splittingFactor = $policy->getSplittingFactorForMonthsToPay() ?? 1;
                return (int) \Carbon\Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

            $totalCommission = 0;
            $totalCharged = 0;

            foreach ($renewalPolicies as $policy) {
                $rates = $this->getWalletCommissionRatesForPolicy($policy);
                $baseRate = $rates['base'];
                $compRate = $rates['complementary'];
                $apiAt = $policy->apiAt($this->date);

                $commission = $policy->getWalletTotalCommissionAt($this->date, $baseRate, $compRate);
                $totalCommission += $commission;
                $totalCharged += $policy->getTotalChargedAmountAt($this->date);

                $personalWallet->addActivePolicy([
                    'policy' => $policy,
                    'total_api' => $policy->totalApiAt($this->date),
                    'total_commission' => $commission,
                    'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date),
                    'base_api' => $apiAt['base_api'],
                    'base_rate' => $baseRate,
                    'base_commission' => $policy->getWalletBaseCommissionAt($this->date, $baseRate),
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date),
                    'complementary_api' => $apiAt['complementary_api'],
                    'complementary_rate' => $compRate,
                    'complementary_commission' => $policy->getWalletComplementaryCommissionAt($this->date, $compRate),
                ]);
            }

            $personalWallet->active_charged = $totalCharged;
            $personalWallet->commission_receivable = $totalCommission;
            Log::info("{$this->getCommissionRole()} {$this->user->name}: Wallet UNLOCKED — {$renewalPolicies->count()} policies, commission {$totalCommission}€");
        } else {
            Log::info("{$this->getCommissionRole()} {$this->user->name}: Wallet value {$totalApi}€ ({$allWalletPolicies->count()} policies, locked)");
        }
    }

    protected function getWalletCommissionRatesForPolicy(Policy $policy)
    {
        $rates = CommissionSetting::getInsuranceRates('wallet', $this->getCommissionRole(), $policy->insuranceType->slug, $this->date);

        // Fallback to Consultant rates if no role-specific wallet rates exist
        if ($rates['base_commission'] == 0 && $rates['complementary_commission'] == 0) {
            $rates = CommissionSetting::getInsuranceRates('wallet', 'Consultant', $policy->insuranceType->slug, $this->date);
        }

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
        ];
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

        // Calculate wallet value (always visible) + commission if manually unlocked
        $this->calculateWalletValue();

        foreach ($this->user->subordinatesAt($this->date) as $subordinate) {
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

        $personalWallet = $this->commissionsSummary->getPersonalWallet();
        $walletCommission = $personalWallet->commission_receivable ?? 0;

        $grossCommission = round($totalCommissionToReceive - $totalCommissionToReturn + $teamFunding->commission_receivable + $walletCommission, 2);

        $this->commissionsSummary->total_api = round($totalAPI, 2);
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = round($teamMonth->commission_refund, 2);
        $this->commissionsSummary->total_charged = round($teamMonth->active_charged - $teamMonth->cancelled_charged, 2);
        Log::info("Comissão bruta: {$grossCommission}");

        if ($grossCommission >= 0) {
            $retentionFundCommission = self::computeRetentionFund($grossCommission, $this->user->id, $this->month, $this->year, $this->date);
            $finalCommission = round($grossCommission - $retentionFundCommission, 2);
            Log::info("Fundo de retenção (capped): {$retentionFundCommission}");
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
