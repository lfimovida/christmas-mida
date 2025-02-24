<?php

namespace App\Services\Commissions;

use App\Models\Policy;
use App\Models\User;
use App\Services\WalletUnlock\ConsultantWalletUnlock;
use Carbon\Carbon;
use App\Services\Commissions\CommissionSummary;
use Illuminate\Support\Facades\Log;

class ConsultantCommission implements CommissionInterface
{
    protected User $consultant;
    protected Carbon $date;
    protected CommissionSummary $commissionsSummary;

    public function __construct(User $consultant, Carbon $date = null)
    {
        $this->consultant = $consultant;
        $this->date = $date ?? Carbon::now();
        $this->commissionsSummary = new CommissionSummary();
    }

    private function getCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.first_year_commissions.Consultant");
        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
        ];
    }

    private function getWalletCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.unlocked_wallet_commitions.Consultant");

        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
        ];
    }


    public function calculate()
    {
        $walletUnlockVerifier = new ConsultantWalletUnlock($this->consultant, $this->date);
        $unlockResult = $walletUnlockVerifier->verify();

        Log::info("\n--------------------------------------------------");
        [$totalPoliciesCreatedInMonth, $totalAPIInMonth, $totalCommissionToReceiveInMonth] = $this->calculateTotalToReceiveInMonth();
        [$totalPoliciesCancelledInMonth, $totalAPICancelledInMonth, $totalCancelledInMonth] = $this->calculateTotalCancelledInMonth();

        Log::info("Total API in the current month: " . $totalAPIInMonth);
        Log::info("Total policies created in the current month: " . $totalPoliciesCreatedInMonth);

        if ($totalCommissionToReceiveInMonth >= $totalCancelledInMonth) {
            $totalToReceive = $totalCommissionToReceiveInMonth;
            Log::info("Total to receive based on API: " . $totalToReceive);
        } else {
            $totalToReceive = abs($totalCommissionToReceiveInMonth);
            Log::info("Total to return based on API: " . $totalToReceive);
        }

        Log::info("Total API Cancelled in the current month: " . $totalAPICancelledInMonth);
        Log::info("Total policies cancelled in the current month: " . $totalPoliciesCancelledInMonth);
        Log::info("Total commission to be returned for API: " . $totalCancelledInMonth);

        [$totalPoliciesGlobalWallet, $totalAPIGlobalWallet] = $this->calculateGlobalWalletInAPI();
        Log::info("Total global wallet in API: " . $totalAPIGlobalWallet);
        Log::info("Total policies in the global wallet: " . $totalPoliciesGlobalWallet);

        [$totalPoliciesCancelledGlobalWallet, $totalAPICancelledGlobalWallet] = $this->calculateCancelledGlobalWalletInAPI();

        Log::info("Total global wallet cancelled in API: " . $totalAPICancelledGlobalWallet);
        Log::info("Total policies cancelled in the global wallet: " . $totalPoliciesCancelledGlobalWallet);

        $totalToReceiveFromWallet = $this->calculateTotalToReceiveFromWallet($this->date);
        if ($totalToReceiveFromWallet >= 0) {
            Log::info("Commission to receive from wallet: " . $totalToReceiveFromWallet);
        }

        $totalPayment = $totalCommissionToReceiveInMonth - $totalCancelledInMonth + $totalToReceiveFromWallet;


        if ($totalPayment >= 0) {
            $retentionFundCommission = $totalPayment * config('commissions.retention_fund_percentage');
            $finalCommission = $totalPayment - $retentionFundCommission;
            Log::info("Retention fund (5%) for the current month: " . $retentionFundCommission);
            Log::info("Final commission for the current month: " . $finalCommission);
        } else {
            $finalCommission = abs($totalPayment);
            Log::info("Final payment for the month - Amount to return: " . $finalCommission);
        }

        /// Temporary
        $this->consultant->wallet_unlocked = $unlockResult['initialUnlockStatus'];
        $this->consultant->unlock_start_date = $unlockResult['initialUnlockStartDate'];
        $this->consultant->save();


        return [
            'totalAPIInMonth' => $totalAPIInMonth,
            'totalCommissionToReceiveInMonth' => $totalCommissionToReceiveInMonth,
            'totalAPICancelledInMonth' => $totalAPICancelledInMonth,
            'totalCancelledInMonth' => $totalCancelledInMonth,
            'totalAPIGlobalWallet' => $totalAPIGlobalWallet,
            'totalToReceiveFromWallet' => $totalToReceiveFromWallet,
            'commissionsSummary' => $this->commissionsSummary
        ];
    }

    public function calculateTotalAPICanceledInMonth()
    {
        return $this->consultant->visiblePolicies($this->date)
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function calculateTotalAPIInMonth(Carbon $data)
    {
        return $this->consultant->visiblePolicies($this->date)
            ->whereYear('start_date', $data->year)
            ->whereMonth('start_date', $data->month)
            ->where(function ($query) use ($data) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $data);
            })
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function calculateGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies($this->date)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();


        $totalApi = $policies->sum(fn($policy) => $policy->totalAPI());

        return [$policies->count(), $totalApi];
    }

    public function calculateCancelledGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies($this->date)->where('cancel_date', '<', $this->date)->get();

        if ($policies->isEmpty()) {
            return [0, 0];
        }
        $personalwallet = $this->commissionsSummary->getPersonal()->getDetail('wallet');

        $totalAPI = $policies->sum(function ($policy) use ($personalwallet) {
            $policySummary = $policy->toArray();
            $personalwallet->addCancelledPolicy($policySummary);
            return $policy->totalAPI();
        });

        $personalwallet->addTotalAPICancelled($totalAPI);
        $personalwallet->addComissionToReturnFromAPI($totalAPI);
        return [$policies->count(), $totalAPI];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->consultant->wallet_unlocked) {
            return 0;
        }

        $personalwallet = $this->commissionsSummary->getPersonal()->getDetail('wallet');

        $policies = $this->consultant->visiblePolicies($this->date)
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = GenericCommissionMethods::getSplittingFactorForMonthsToPayFromPolicy($policy) ?? 1;
                return Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

        if ($policies->isEmpty()) {
            return 0;
        }

        $totalCommission = 0;
        $totalAPI = 0;

        foreach ($policies as $policy) {
            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];

            $totalAPI += $policy->totalAPI();
            $commission = ($policy->base_api * $baseCommissionRate +
                $policy->complementary_api * $complementaryCommissionRate) /
                GenericCommissionMethods::getSplittingFactorForCommissionFromPolicy($policy);

            $policySummary = array_merge($policy->toArray(), [
                'base_rate' => $baseCommissionRate,
                'complementary_rate' => $complementaryCommissionRate,
                'commission' => $commission,
            ]);

            $personalwallet->addActivePolicy($policySummary);
            $totalCommission += $commission;
        }

        $personalwallet->addTotalAPI($totalAPI);
        $personalwallet->addCommissionToReceiveFromAPI($totalCommission);
        return $totalCommission;
    }

    public function calculateTotalToReceiveInMonth()
    {

        $personalMonth = $this->commissionsSummary->getPersonal()->getDetail('month');

        $policies = $this->consultant->visiblePolicies($this->date)
            ->with('insuranceType')
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();


        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        $allowedRappelSlugs = config("commissions.rappel.Consultant.insurance_types_slugs") ?? [];

        $totalCommission = 0;
        $totalAPIForRappel = 0;
        $totalAPIInMonth = 0;
        Log::info("Active policies in month:");

        foreach ($policies as $policy) {
            $insuranceSlug = $policy->insuranceType->slug;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $commission = ($policy->base_api * $baseCommissionRate) +
                ($policy->complementary_api * $complementaryCommissionRate);
            $totalCommission += $commission;

            $policyAPI = $policy->base_api + $policy->complementary_api;
            $totalAPIInMonth += $policyAPI;

            $currentAPIForRappel = 0;
            $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
            if ($allowedForRappel) {
                $currentAPIForRappel = $policyAPI;
                $totalAPIForRappel += $policyAPI;
            }

            Log::info("Policy {$policy->id} -> API : {$policyAPI}, Commission: {$commission}, Insurance type: {$policy->insuranceType->name}, Rappel Amount: {$currentAPIForRappel}");

            $policySummary = array_merge($policy->toArray(), [
                'base_rate' => $baseCommissionRate,
                'complementary_rate' => $complementaryCommissionRate,
                'commission' => $commission,
                'allowed_for_rappel' => $allowedForRappel
            ]);

            $personalMonth->addActivePolicy($policySummary);
        }

        $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;

        $personalMonth->addTotalAPI($totalAPIInMonth);
        $personalMonth->addCommissionToReceiveFromAPI($totalCommission);
        $personalMonth->addRappelCommissionToReceive($rappelToReceive);

        return [$policies->count(), $totalAPIInMonth, $totalCommission + $rappelToReceive];
    }


    public function calculateRappel(float $totalApi): float
    {
        if ($totalApi == 0) {
            return 0;
        }

        $rappelValues = config("commissions.rappel.Consultant.values") ?? [];

        if (empty($rappelValues)) {
            return 0;
        }

        return collect($rappelValues)
            ->filter(fn($value, $key) => $totalApi >= (float) $key)
            ->max() ?? 0;
    }


    public function paidMonths(Carbon $startDate, Carbon $endData)
    {
        return (($endData->year - $startDate->year) * 12 + $endData->month - $startDate->month + 1);
    }

    public function totalProducedOnStartDate(Carbon $startDate)
    {
        return $this->calculateTotalAPIInMonth($startDate);
    }

    public function calculateTotalCancelledInMonth()
    {
        $rappelByYearMonth = [];
        $totalCommissionToReturn = 0;
        $totalCancelledPolicies = 0;
        $totalAPICancelled = 0;
        $personalMonth = $this->commissionsSummary->getPersonal()->getDetail('month');

        $policies = $this->consultant->visiblePolicies($this->date)
            ->whereNotNull('cancel_date')
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) + 1 < 13', [$this->date])
            ->get();

        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        Log::info("Cancelled policies in month:");


        foreach ($policies as $policy) {
            $parsedStartDate = Carbon::parse($policy->start_date);
            $parsedCancelDate = Carbon::parse($policy->cancel_date);

            $paidMonths = $this->paidMonths($parsedStartDate, $parsedCancelDate);
            $cancelledApi = $policy->base_api + $policy->complementary_api;
            $totalAPICancelled += $cancelledApi;
            $monthsToPay = 12 - $paidMonths;


            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];

            $commissionToReturn = (($policy->base_api / 12) * $monthsToPay * $baseCommissionRate) +  (($policy->complementary_api / 12) * $monthsToPay * $complementaryCommissionRate);
            $totalProducedAtStartDate = $this->totalProducedOnStartDate($parsedStartDate);
            Log::info("TOTAL PRODUCED ON START DATE " . $totalProducedAtStartDate);

            $keyStr = "{$parsedStartDate->year}-{$parsedStartDate->month}";
            if (!isset($rappelByYearMonth[$keyStr])) {
                $rappelByYearMonth[$keyStr] = [
                    'produced' => $totalProducedAtStartDate,
                    'cancelled' => $cancelledApi
                ];
            } else {
                $rappelByYearMonth[$keyStr]['cancelled'] += $cancelledApi;
            }

            Log::info("Policy {$policy->id} -> Cancelled API : {$cancelledApi}, Months to Return: {$monthsToPay},  Commission to return: {$commissionToReturn}");

            $policySummary = array_merge($policy->toArray(), [
                'base_rate' => $baseCommissionRate,
                'complementary_rate' => $complementaryCommissionRate,
                'commission_to_return' => $commissionToReturn,
                'months_paid' => $paidMonths,
            ]);

            $personalMonth->addCancelledPolicy($policySummary);


            $totalCommissionToReturn += $commissionToReturn;
            $totalCancelledPolicies++;
        }

        $rappelAmountToReturn = 0;
        foreach ($rappelByYearMonth as $key => $value) {
            $producedRappel = $this->calculateRappel($value['produced']);
            $rappelAfterCancellation = $this->calculateRappel($value['produced'] - $value['cancelled']);
            $rappelAmountToReturn += $producedRappel - $rappelAfterCancellation;
        }

        $personalMonth->addTotalAPICancelled($totalAPICancelled);
        $personalMonth->addComissionToReturnFromAPI($totalCommissionToReturn);
        $personalMonth->addRappelCommissionToReturn($rappelAmountToReturn);


        return [$totalCancelledPolicies, $totalAPICancelled, $rappelAmountToReturn + $totalCommissionToReturn];
    }
}
