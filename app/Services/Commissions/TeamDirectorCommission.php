<?php

namespace App\Services\Commissions;

use App\Models\Policy;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class TeamDirectorCommission implements CommissionInterface
{
    protected User $teamDirector;
    protected Carbon $date;

    public function __construct(User $teamDirector, Carbon $date = null)
    {
        $this->teamDirector = $teamDirector;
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

    private function getCommissionRatesForPolicy(Policy $policy): array
    {
        $userRole = $this->teamDirector->getRoleNames()->first();

        $configFile = $this->teamDirector->team_wallet_unlocked ? config("commissions.unlocked_wallet_commitions.$userRole") : config("commissions.first_year_commissions.$userRole");

        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
            'extra_base' => $commissionData['extra_base_commission'] ?? 0,
            'extra_complementary' => $commissionData['extra_complementary_commission'] ?? 0,
        ];
    }


    public function calculate()
    {
        Log::info("\n--------------------------------------------------");

        dd($this->calculateTeamCommission());

        // Implement specific commission logic for Consultants
        return [
            'role' => 'Consultant',
            'commission' => 500, // Example calculation
        ];
    }

    private function teamPolicies()
    {
        return Policy::whereIn('user_id', $this->teamDirector->subordinates()->pluck('id'))
            ->with('insuranceType');
    }

    private function policyBelongsToWallet(Policy $policy): bool
    {
        return $policy->start_date->diffInMonths($this->date) + 1 >= 13;
    }

    private function isWalletCommissionMonth(Policy $policy): bool
    {
        $monthsPassed = $policy->start_date->diffInMonths($this->date);
        $splittingFactor = $this->getSplittingFactorForMonthsToPayFromPolicy($policy) ?? 1;
        return $monthsPassed % $splittingFactor === 0;
    }

    public function calculateGlobalWalletAPI(): array
    {
        $policies = $this->teamPolicies()
            ->whereNull('cancel_date')
            ->where('start_date', '>=', $this->teamDirector->team_unlock_start_date)
            ->get();


        return [$policies->count(), $policies->sum(fn($policy) => $policy->base_api + $policy->complementary_api)];
    }

    public function calculateCancelledGlobalWalletAPI(): array
    {
        $policies = $this->teamPolicies()
        ->whereNotNull('cancel_date')
        ->where('start_date', '>=', $this->teamDirector->team_unlock_start_date)
        ->get();

        return [$policies->count(), $policies->sum(fn($policy) => $policy->base_api + $policy->complementary_api)];
    }

    public function calculateTotalToReceiveFromWallet(): array
    {
        if (!$this->teamDirector->wallet_unlocked) {
            return [0, 0];
        }

        $policies = $this->teamPolicies()
            ->whereNull('cancel_date')
            ->get()
            ->filter(fn($policy) =>
                $this->policyBelongsToWallet($policy) &&
                $this->isWalletCommissionMonth($policy)
            );

        $totalBaseComplementaryToReceive = $policies->sum(function ($policy) {
            $splittingFactor = $this->getSplittingFactorForCommissionFromPolicy($policy) ?? 1;
            $commissionRates = $this->getCommissionRatesForPolicy($policy);

            return (($policy->base_api * $commissionRates['base']) +
                ($policy->complementary_api * $commissionRates['complementary'])) / $splittingFactor;
        });

        $totalExtraToReceiveForLockedWallets = $policies
            ->filter(fn($policy) =>
                !$policy->user->wallet_unlocked &&
                $policy->user->created_at->toDateString() !== $policy->user->wallet_unlock_date->toDateString()
            )
            ->sum(function ($policy) {
                $splittingFactor = $this->getSplittingFactorForCommissionFromPolicy($policy) ?? 1;
                $commissionRates = $this->getCommissionRatesForPolicy($policy);

                return (($policy->base_api * $commissionRates['extra_base']) +
                    ($policy->complementary_api * $commissionRates['extra_complementary'])) / $splittingFactor;
            });

        return [$totalBaseComplementaryToReceive, $totalExtraToReceiveForLockedWallets];
    }


    public function calculateTotalToReceiveInMonth(): array
    {
        $policies = $this->teamPolicies()
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where(function ($query) {
                $query->whereNull('cancel_date')->orWhere('cancel_date', '>', $this->date);
            })
            ->get();

        $totalBase = $policies->sum(fn($policy) => $policy->base_api);
        $totalComplementary = $policies->sum(fn($policy) => $policy->complementary_api);
        $totalBaseComplementaryToReceive = $policies->sum(
            function ($policy) {
                $commissionRates = $this->getCommissionRatesForPolicy($policy);
                $baseCommissionRate = $commissionRates['base'];
                $complementaryCommissionRate = $commissionRates['complementary'];
                return ($policy->base_api * $baseCommissionRate) + ($policy->complementary_api * $complementaryCommissionRate);
            }
        );

        $totalApi = $totalBase + $totalComplementary;
        $rappelToReceive = $this->calculateRappel($totalApi);

        return [$policies->count(), $totalApi, $totalBaseComplementaryToReceive + $rappelToReceive];
    }


    public function calculateRappel(float $totalApi): float
    {
        if ($totalApi == 0) {
            return 0;
        }

        $userRole = $this->teamDirector->getRoleNames()->first();
        $rappelValues = config("commissions.rappel.$userRole.values") ?? [];

        if (empty($rappelValues)) {
            return 0;
        }

        return collect($rappelValues)
            ->filter(fn($value, $key) => $totalApi >= (float) $key)
            ->max() ?? 0;
    }


    public function calculateTotalCancelledInMonth(): array
    {
        $policies = $this->teamPolicies()
            ->whereNotNull('cancel_date')
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->get()
            ->reject(fn($policy) => $this->policyBelongsToWallet($policy));

        $totalAPICancelled = $policies->sum(fn($policy) => $policy->base_api + $policy->complementary_api);

        $totalCommissionToReturn = $policies->sum(function ($policy) {
            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            return ($policy->base_api * $commissionRates['base']) + ($policy->complementary_api * $commissionRates['complementary']);
        });

        return [$policies->count(), $totalAPICancelled, $totalCommissionToReturn];
    }

    public function calculateTeamCommission()
    {

        [$totalPoliciesMade, $totalAPI,  $totalCommissionToReceive] = $this->calculateTotalToReceiveInMonth();
        [$totalPoliciesCancelled, $totalAPICancelled, $totalCommissionToReturn] = $this->calculateTotalCancelledInMonth();

        [$totalGlobalWalletPolicies, $totalGlobalWalletAPI] = $this->calculateGlobalWalletAPI();
        [$totalCancelledGlobalWalletPolicies, $totalCancelledGlobalWalletAPI] = $this->calculateCancelledGlobalWalletAPI();
        [$totalBaseComplementary, $totalExtra] = $this->calculateTotalToReceiveFromWallet();

        $totalPayment = $totalCommissionToReceive - $totalCommissionToReturn;

        return [
            'total_policies_made' => $totalPoliciesMade,
            'total_api' => $totalAPI,
            'total_commission_to_receive' => $totalCommissionToReceive,
            'total_cancelled_policies' => $totalPoliciesCancelled,
            'total_cancelled_api' => $totalAPICancelled,
            'total_cancelled_commission' => $totalCommissionToReturn,
            'total_wallet_policies' => $totalGlobalWalletPolicies,
            'total_wallet_api' => $totalGlobalWalletAPI,
            'total_wallet_to_receive' => $totalPayment
        ];
    }
}
