<?php

namespace App\Services\Commissions;

use App\Models\Policy;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ConsultantCommission implements CommissionInterface
{
    protected User $consultant;
    protected Carbon $date;

    public function __construct(User $consultant, Carbon $date = null)
    {
        $this->consultant = $consultant;
        $this->date = $date ?? Carbon::now();
    }

    private function getSplittingFactorForMonthsToPayFromPolicy($policy)
    {
        $factors_list = config('commissions.splitting_factor_for_months_to_pay');
        if (!$policy->paymentSplitting) {
            return 1;
        }
        return $factors_list[$policy->paymentSplitting->name] ?? 1;
    }

    private function getSplittingFactorForCommissionFromPolicy(Policy $policy)
    {
        $factors_list = config('commissions.splitting_factor_for_comission');
        if (!$policy->paymentSplitting) {
            return 1;
        }
        return $factors_list[$policy->paymentSplitting->name] ?? 1;
    }

    private function getCommissionRatesForPolicy(Policy $policy)
    {
        $userRole = $this->consultant->getRoleNames()->first();

        $configFile = $this->consultant->wallet_unlocked ? config("commissions.unlocked_wallet_commitions.$userRole") : config("commissions.first_year_commissions.$userRole");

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
        Log::info("\n--------------------------------------------------");
        list($totalPoliciesCreatedInMonth, $totalCommissionToReceiveInMonth) = $this->calculateTotalToReceiveInMonth();
        list($totalPoliciesCancelledInMonth, $totalCancelledInMonth) = $this->calculateTotalCancelledInMonth();

        $totalAPIInMonth = $this->calculateTotalAPIInMonth($this->date);

        Log::info("Total API in the current month: " . $totalAPIInMonth);
        Log::info("Total policies created in the current month: " . $totalPoliciesCreatedInMonth);

        if ($totalCommissionToReceiveInMonth >= $totalCancelledInMonth) {
            $totalToReceive = $totalCommissionToReceiveInMonth;
            Log::info("Total to receive based on API: " . $totalToReceive);
        } else {
            $totalToReceive = abs($totalCommissionToReceiveInMonth);
            Log::info("Total to return based on API: " . $totalToReceive);
        }

        $totalAPICancelledInMonth = $this->calculateTotalAPICanceledInMonth();
        Log::info("Total API Cancelled in the current month: " . $totalAPICancelledInMonth);
        Log::info("Total policies cancelled in the current month: " . $totalPoliciesCancelledInMonth);
        Log::info("Total commission to be returned for API: " . $totalCancelledInMonth);

        list($totalPoliciesGlobalWallet, $totalAPIGlobalWallet) = $this->calculateGlobalWalletInAPI();
        Log::info("Total global wallet in API: " . $totalAPIGlobalWallet);
        Log::info("Total policies in the global wallet: " . $totalPoliciesGlobalWallet);

        list($totalPoliciesCancelledGlobalWallet, $totalAPICancelledGlobalWallet) = $this->calculateCancelledGlobalWalletInAPI();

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

        dd("HERE");

        // Implement specific commission logic for Consultants
        return [
            'role' => 'Consultant',
            'commission' => 500, // Example calculation
        ];
    }

    public function calculateTotalAPICanceledInMonth()
    {
        return $this->consultant->visiblePolicies()
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function calculateTotalAPIInMonth(Carbon $data)
    {
        return $this->consultant->visiblePolicies()
            ->whereYear('start_date', $data->year)
            ->whereMonth('start_date', $data->month)
            ->where(function ($query) use ($data) {
                $query->whereNull('cancel_date')
                    ->orWhere(function ($subQuery) use ($data) {
                        $subQuery->whereYear('cancel_date', '!=', $data->year)
                            ->whereMonth('cancel_date', '!=', $data->month);
                    });
            })
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function calculateGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies()
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere(function ($subQuery) {
                        $subQuery->whereYear('cancel_date', '>', $this->date->year)
                            ->orWhere(function ($innerQuery) {
                                $innerQuery->whereYear('cancel_date', '=', $this->date->year)
                                    ->whereMonth('cancel_date', '>=', $this->date->month);
                            });
                    });
            })
            ->get();

        $totalApi = $policies->sum(fn($policy) => $policy->totalAPI());

        return [$policies->count(), $totalApi];
    }

    public function calculateCancelledGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies()->where('cancel_date', '<', $this->date)->get();

        $totalApi = $policies->sum(fn($policy) => $policy->totalAPI());


        return [$policies->count(), $totalApi];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->consultant->wallet_unlocked) {
            return 0;
        }

        return $this->consultant->visiblePolicies()
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = $this->getSplittingFactorForMonthsToPayFromPolicy($policy) ?? 1;
                return $policy->start_date->diffInMonths($this->date) % $splittingFactor === 0;
            })
            ->sum(function ($policy) {
                $commissionRates = $this->getCommissionRatesForPolicy($policy);
                $baseCommissionRate = $commissionRates['base'];
                $complementaryCommissionRate = $commissionRates['complementary'];

                return ($policy->base_api * $baseCommissionRate +
                    $policy->complementary_api * $complementaryCommissionRate) /
                    $this->getSplittingFactorForCommissionFromPolicy($policy);
            });
    }

    public function calculateTotalToReceiveInMonth()
    {
        $policies = $this->consultant->visiblePolicies()
            ->with('insuranceType')
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere(function ($subQuery) {
                        $subQuery->whereYear('cancel_date', '!=', $this->date->year)
                            ->whereMonth('cancel_date', '!=', $this->date->month);
                    });
            })
            ->get();


        if ($policies->isEmpty()) {
            return [0, 0];
        }

        $userRole = $this->consultant->getRoleNames()->first();
        $allowedRappelSlugs = config("commissions.rappel.$userRole.insurance_types_slugs") ?? [];

        $totalComissao = 0;
        $totalApiForRappel = 0;
        Log::info("Active policies in month:");

        foreach ($policies as $policy) {
            $insuranceSlug = $policy->insuranceType->slug;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $commission = ($policy->base_api * $baseCommissionRate) +
                ($policy->complementary_api * $complementaryCommissionRate);
            $totalComissao += $commission;

            $policyAPI = $policy->base_api + $policy->complementary_api;


            $currentAPIForRappel = 0;
            Log::info("INSURANCE SLUG {$insuranceSlug}");
            Log::info($allowedRappelSlugs);
            $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
            if ($allowedForRappel) {
                $currentAPIForRappel = $policyAPI;
                $totalApiForRappel += $policyAPI;
            }

            Log::info("Policy {$policy->id} -> API : {($policyAPI)}, Commission: {$commission}, Insurance type: {$policy->insuranceType->name}, Rappel Amount: {$currentAPIForRappel}");
        }

        $rappelAReceber = $totalApiForRappel > 0 ? $this->calculateRappel($totalApiForRappel) : 0;

        return [$policies->count(), $totalComissao + $rappelAReceber];
    }


    public function calculateRappel(float $totalApi): float
    {
        if ($totalApi == 0) {
            return 0;
        }

        $userRole = $this->consultant->getRoleNames()->first();
        $rappelValues = config("commissions.rappel.$userRole.values") ?? [];

        if (empty($rappelValues)) {
            return 0;
        }

        return collect($rappelValues)
            ->filter(fn($value, $key) => $totalApi >= (float) $key)
            ->max() ?? 0;
    }


    public function paidMonths(Carbon $startDate, Carbon $dataTermino)
    {
        return (($dataTermino->year - $startDate->year) * 12 + $dataTermino->month - $startDate->month + 1);
    }

    public function commissionToReturn($policy, $monthsToPay)
    {
        $commissionRates = $this->getCommissionRatesForPolicy($policy);
        $baseCommissionRate = $commissionRates['base'];
        $complementaryCommissionRate = $commissionRates['complementary'];

        return (($policy->base_api / 12) * $monthsToPay * $baseCommissionRate) +  (($policy->complementary_api / 12) * $monthsToPay * $complementaryCommissionRate);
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

        $policies = $this->consultant->visiblePolicies()
            ->whereNotNull('cancel_date')
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) + 1 < 13', [$this->date])
            ->get();

        if ($policies->isEmpty()) {
            return [0, 0];
        }

        Log::info("Cancelled policies in month:");


        foreach ($policies as $policy) {
            $paidMonths = $this->paidMonths($policy->start_date, $policy->cancel_date);
            $cancelledApi = $policy->base_api + $policy->complementary_api;
            $monthsToPay = 12 - $paidMonths;
            $commissionToReturn = $this->commissionToReturn($policy, $monthsToPay);
            $totalProducedAtStartDate = $this->totalProducedOnStartDate($policy->start_date);

            $keyStr = "{$policy->start_date->year}-{$policy->start_date->month}";
            if (!isset($rappelByYearMonth[$keyStr])) {
                $rappelByYearMonth[$keyStr] = [
                    'produced' => $totalProducedAtStartDate,
                    'cancelled' => $cancelledApi
                ];
            } else {
                $rappelByYearMonth[$keyStr]['cancelled'] += $cancelledApi;
            }

            Log::info("Policy {$policy->id} -> Cancelled API : {$cancelledApi}, Months to Return: {$monthsToPay},  Commission to return: {$commissionToReturn}");

            $totalCommissionToReturn += $commissionToReturn;
            $totalCancelledPolicies++;
        }

        $rappelAmountToReturn = 0;
        foreach ($rappelByYearMonth as $key => $value) {
            $producedRappel = $this->calculateRappel($value['produced']);
            $rappelAfterCancellation = $this->calculateRappel($value['produced'] - $value['cancelled']);
            $rappelAmountToReturn += $producedRappel - $rappelAfterCancellation;
        }

        return [$totalCancelledPolicies, $rappelAmountToReturn + $totalCommissionToReturn];
    }
}
