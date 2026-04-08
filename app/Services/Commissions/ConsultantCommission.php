<?php

namespace App\Services\Commissions;

use App\Models\CommissionSetting;
use App\Models\Funding;
use App\Models\Policy;
use App\Models\RoleHistory;
use App\Models\User;
use App\Services\WalletUnlock\ConsultantWalletUnlock;
use App\Services\Commissions\GenericCommissionMethods;
use App\Services\Commissions\CommissionSummary;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ConsultantCommission implements CommissionInterface
{
    protected User $consultant;
    protected Carbon $date;
    protected $month;
    protected $year;
    protected CommissionSummary $commissionsSummary;

    public function __construct(User $consultant, $month, $year)
    {
        $this->consultant = $consultant;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
    }

    private function getCommissionRatesForPolicy(Policy $policy, ?Carbon $at = null)
    {
        // Always use Consultant rates for personal commission — even when called
        // for a TeamDirector's personal policies via TD.calculate().
        // The TD's team commission uses separate rates in TeamDirectorCommission.
        // For cancellation refunds, pass $policy->start_date so the historical rate
        // that was actually paid is the same rate that gets refunded.
        $date = $at ?? $this->date;
        $rates = CommissionSetting::getInsuranceRates('first_year', 'Consultant', $policy->insuranceType->slug, $date);

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
        ];
    }

    private function getWalletCommissionRatesForPolicy(Policy $policy, ?Carbon $at = null)
    {
        $date = $at ?? $this->date;
        $rates = CommissionSetting::getInsuranceRates('wallet', 'Consultant', $policy->insuranceType->slug, $date);

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
        ];
    }

    public function calculateTotalAPICanceledInMonth()
    {
        // Filter by cancellation cycle (when we processed the cancellation),
        // not the actual cancel_date set by Real Vida.
        return $this->consultant->policies()
            ->where('cancellation_cycle_year', $this->date->year)
            ->where('cancellation_cycle_month', $this->date->month)
            ->with('priceHistory')
            ->get()
            ->sum(function ($policy) {
                $cancelDate = $policy->cancel_date ? Carbon::parse($policy->cancel_date) : $this->date;
                return $policy->totalApiAt($cancelDate);
            });
    }

    public function calculateTotalAPIInMonth(Carbon $data)
    {
        // Regular commission calculation - don't filter by unlock_start_date
        return $this->consultant->policies()
            ->whereYear('start_date', $data->year)
            ->whereMonth('start_date', $data->month)
            ->where('is_reactivated', false)
            ->where(function ($query) use ($data) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $data);
            })
            ->with('priceHistory')
            ->get()
            ->sum(fn($policy) => $policy->totalApiAt($data));
    }

    public function calculateGlobalWalletInAPI()
    {
        // Wallet includes ALL policies 12+ months old, regardless of unlock_start_date
        $policies = $this->consultant->policies()
            ->with(['paymentSplitting', 'insuranceType', 'user', 'priceHistory'])
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();


        $totalApi = $policies->sum(fn($policy) => $policy->totalApiAt($this->date));

        return [$policies->count(), $totalApi];
    }

    public function calculateCancelledGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies($this->date)->where('cancel_date', '<', $this->date)->get();

        if ($policies->isEmpty()) {
            return [0, 0];
        }
        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;
        $totalCommissionRefund = 0;

        foreach ($policies as $policy) {
            // Calculate refund for policies whose cancellation was processed in THIS commission cycle
            // (cancellation_cycle_year/month, not the actual cancel_date)
            $cancelledThisMonth = $policy->cancellation_cycle_year === $this->date->year &&
                $policy->cancellation_cycle_month === $this->date->month;

            // "Was in wallet" means the policy was 12+ months old AT THE CANCEL DATE
            // (not at the target commission month).
            $startDate = Carbon::parse($policy->start_date);
            $cancelDate = $policy->cancel_date ? Carbon::parse($policy->cancel_date) : $this->date;
            $wasInWallet = $startDate->diffInMonths($cancelDate) >= 12;

            $commissionRefund = 0;
            $baseRate = 0;
            $complementaryRate = 0;
            $apiAt = $policy->apiAt($cancelDate);

            if ($cancelledThisMonth && $wasInWallet && $this->consultant->wallet_unlocked) {
                // Use the wallet rate in force at the policy's start_date so the refund
                // matches the historical commission rate that was actually paid.
                $commissionRates = $this->getWalletCommissionRatesForPolicy($policy, $startDate);
                $baseRate = $commissionRates['base'];
                $complementaryRate = $commissionRates['complementary'];
                $commissionRefund = $policy->getWalletTotalCommissionAt($cancelDate, $baseRate, $complementaryRate);
                $totalCommissionRefund += $commissionRefund;

                Log::info("Wallet refund for cancelled policy {$policy->number}: €{$commissionRefund}");
            }

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policy->totalApiAt($cancelDate),
                'total_commission' => $commissionRefund,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($cancelDate),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $baseRate,
                'base_commission' => $cancelledThisMonth && $wasInWallet ? $policy->getWalletBaseCommissionAt($cancelDate, $baseRate) : 0,
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($cancelDate),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $complementaryRate,
                'complementary_commission' => $cancelledThisMonth && $wasInWallet ? $policy->getWalletComplementaryCommissionAt($cancelDate, $complementaryRate) : 0,
            ];
            $personalWallet->addCancelledPolicy($policySummary);
            $totalAPICancelled += $policy->totalApiAt($cancelDate);
            $totalCancelledCharged += $policy->getTotalChargedAmountAt($cancelDate);
        }

        $personalWallet->cancelled_api = $totalAPICancelled;
        $personalWallet->cancelled_charged = $totalCancelledCharged;
        $personalWallet->commission_refund = $totalCommissionRefund;


        return [$policies->count(), $totalAPICancelled];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->consultant->wallet_unlocked) {
            return 0;
        }

        $totalCommission = 0;
        $totalCharged = 0;
        $totalAPI = 0;


        // Wallet includes ALL policies 12+ months old, regardless of unlock_start_date
        $policies = $this->consultant->policies()
            ->with(['paymentSplitting', 'insuranceType', 'user', 'priceHistory'])
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = $policy->getSplittingFactorForMonthsToPay() ?? 1;
                return (int) Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

        if ($policies->isEmpty()) {
            return;
        }

        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        $totalCommission = 0;
        $totalCharged = 0;
        $totalAPI = 0;

        foreach ($policies as $policy) {
            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $apiAt = $policy->apiAt($this->date);

            $totalAPI += $policy->totalApiAt($this->date);
            $totalCharged += $policy->getTotalChargedAmountAt($this->date);

            $commission = $policy->getWalletTotalCommissionAt($this->date, $baseCommissionRate, $complementaryCommissionRate);
            $totalCommission += $commission;

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policy->totalApiAt($this->date),
                'total_commission' => $commission,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $baseCommissionRate,
                'base_commission' => $policy->getWalletBaseCommissionAt($this->date, $baseCommissionRate),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $complementaryCommissionRate,
                'complementary_commission' => $policy->getWalletComplementaryCommissionAt($this->date, $complementaryCommissionRate),
            ];

            $personalWallet->addActivePolicy($policySummary);
        }

        // Wallet catch-up: for reactivated policies, calculate missed renewal months
        $reactivatedPolicies = $policies->filter(fn($p) => $p->is_reactivated);
        foreach ($reactivatedPolicies as $policy) {
            $missedMonths = \App\Models\PolicyStatusHistory::getMissedWalletMonths($policy, $this->date);
            if (empty($missedMonths)) {
                continue;
            }

            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);
            $splittingFactor = $policy->getSplittingFactorForMonthsToPay() ?? 1;
            $catchUpCommission = 0;
            $eligibleMonths = [];

            foreach ($missedMonths as $missed) {
                $missedDate = Carbon::create($missed['year'], $missed['month'])->endOfMonth();
                // Check splitting alignment (same filter as the main wallet query)
                $monthsDiff = (int) Carbon::parse($policy->start_date)->diffInMonths($missedDate);
                if ($monthsDiff % $splittingFactor !== 0) {
                    continue;
                }
                $monthCommission = $policy->getWalletTotalCommissionAt($missedDate, $commissionRates['base'], $commissionRates['complementary']);
                $catchUpCommission += $monthCommission;
                $eligibleMonths[] = $missed['month'] . '/' . $missed['year'];
            }

            if ($catchUpCommission > 0) {
                $catchUpMonthCount = count($eligibleMonths);
                Log::info("Wallet catch-up for reactivated policy {$policy->number}: {$catchUpMonthCount} missed months, €{$catchUpCommission}");

                $apiAt = $policy->apiAt($this->date);
                $policySummary = [
                    'policy' => $policy,
                    'total_api' => $policy->totalApiAt($this->date),
                    'total_commission' => $catchUpCommission,
                    'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date) * $catchUpMonthCount,
                    'base_api' => $apiAt['base_api'],
                    'base_rate' => $commissionRates['base'],
                    'base_commission' => $policy->getWalletBaseCommissionAt($this->date, $commissionRates['base']) * $catchUpMonthCount,
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date) * $catchUpMonthCount,
                    'complementary_api' => $apiAt['complementary_api'],
                    'complementary_rate' => $commissionRates['complementary'],
                    'complementary_commission' => $policy->getWalletComplementaryCommissionAt($this->date, $commissionRates['complementary']) * $catchUpMonthCount,
                    'months_paid' => $catchUpMonthCount,
                    'catch_up_note' => "Recuperação de {$catchUpMonthCount} meses em falta (" . implode(', ', $eligibleMonths) . ")",
                ];

                $personalWallet->addActivePolicy($policySummary);
                $totalCommission += $catchUpCommission;
                $totalCharged += $policy->getTotalChargedAmountAt($this->date) * $catchUpMonthCount;
            }
        }

        // Don't overwrite active_api — it's already set by calculateGlobalWalletInAPI()
        // with the full global wallet value (all active policies)
        $personalWallet->active_charged = $totalCharged;
        $personalWallet->commission_receivable = $totalCommission;
    }

    public function calculateTotalToReceiveInMonth()
    {
        $personalMonth = $this->commissionsSummary->getPersonal();

        // Get paid payments for this month from policy_payments table
        // Use payment_date for paid receipts (actual payment month)
        $paidPayments = \App\Models\PolicyPayment::whereHas('policy', function ($query) {
                $query->where('user_id', $this->consultant->id);
            })
            ->with(['policy', 'policy.insuranceType', 'policy.paymentSplitting'])
            ->where('payment_status', 'paid')
            ->whereYear('payment_date', $this->date->year)
            ->whereMonth('payment_date', $this->date->month)
            ->get();

        if ($paidPayments->isEmpty()) {
            Log::info("No paid payments found for month {$this->month}/{$this->year}");
            
            // FALLBACK: Use policies directly as if PolicyPayment didn't exist
            // This calculates commissions based on policy start_date matching the target month
            // Uses first-year commission rates from config, just like the original system would
            Log::info("Using policy-based calculation (no PolicyPayment records) for month {$this->month}/{$this->year}");
            
            // Get policies that started in this month and are still active
            // NOTE: Don't use visiblePolicies() here as it filters by unlock_start_date
            // which can push forward and exclude valid policies for commission calculation
            // Commissions should be based on actual policy dates, not wallet unlock eligibility
            $policies = $this->consultant->policies()
                ->whereYear('start_date', $this->date->year)
                ->whereMonth('start_date', $this->date->month)
                ->where('is_reactivated', false)
                ->where(function ($query) {
                    $query->whereNull('cancel_date')
                        ->orWhere('cancel_date', '>', $this->date);
                })
                ->with(['insuranceType', 'paymentSplitting'])
                ->get();
            
            if ($policies->isEmpty()) {
                Log::info("No policies found for month {$this->month}/{$this->year}");
                return [0, 0, 0];
            }
            
            Log::info("Found {$policies->count()} policies for month {$this->month}/{$this->year} (using policy data directly)");
            
            $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('Consultant');
            $totalCommission = 0;
            $totalAPIForRappel = 0;
            $totalAPI = 0;
            $totalActiveCharged = 0;
            
            foreach ($policies as $policy) {
                if (!$policy->insuranceType) {
                    Log::error("Policy ID {$policy->id} está sem tipo de seguro definido. Ignorando.");
                    continue;
                }

                $insuranceSlug = $policy->insuranceType->slug;
                $policyStartDate = $policy->start_date ? Carbon::parse($policy->start_date) : $this->date;

                // Use first-year commission rates (same as original system for new policies)
                $commissionRates = $this->getCommissionRatesForPolicy($policy);

                // Calculate using policy API values at start date
                $policyAPI = $policy->totalApiAt($policyStartDate);
                $policyCommission = $policy->getTotalCommissionAt($policyStartDate, $commissionRates['base'], $commissionRates['complementary']);
                $policyCharged = $policy->getTotalChargedAmountAt($policyStartDate);
                $apiAt = $policy->apiAt($policyStartDate);

                $totalCommission += $policyCommission;
                $totalAPI += $policyAPI;
                $totalActiveCharged += $policyCharged;

                // Check if eligible for rappel bonus
                $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
                if ($allowedForRappel) {
                    $totalAPIForRappel += $policyAPI;
                }

                Log::info("Policy {$policy->number} -> API: €{$policyAPI}, Commission: €{$policyCommission}, Charged: €{$policyCharged}, Insurance: {$policy->insuranceType->name}");

                // Create policy summary matching the structure used with PolicyPayment records
                $policySummary = [
                    'policy' => $policy,
                    'total_api' => $policyAPI,
                    'total_commission' => $policyCommission,
                    'charged_base_ammount' => $policy->getChargedBaseAmountAt($policyStartDate),
                    'base_api' => $apiAt['base_api'],
                    'base_rate' => $commissionRates['base'],
                    'base_commission' => $policy->getBaseCommissionAt($policyStartDate, $commissionRates['base']),
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($policyStartDate),
                    'complementary_api' => $apiAt['complementary_api'],
                    'complementary_rate' => $commissionRates['complementary'],
                    'complementary_commission' => $policy->getComplementaryCommissionAt($policyStartDate, $commissionRates['complementary']),
                ];

                $personalMonth->addActivePolicy($policySummary);
            }
            
            // Calculate rappel bonus if applicable
            $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;
            
            // Set summary totals
            $personalMonth->active_api = $totalAPI;
            $personalMonth->active_charged = $totalActiveCharged;
            $personalMonth->bonus_receivable = $rappelToReceive;
            $personalMonth->commission_receivable = $totalCommission + $rappelToReceive;
            
            Log::info("Policy-based calculation complete: API={$totalAPI}, Commission={$totalCommission}, Rappel={$rappelToReceive}, Charged={$totalActiveCharged}");
            
            return [$totalAPI, $totalCommission + $rappelToReceive, $totalActiveCharged];
        }

        Log::info("Found {$paidPayments->count()} paid payments in month {$this->month}/{$this->year}");

        $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('Consultant');

        $totalCommission = 0;
        $totalAPIForRappel = 0;
        $totalAPI = 0;
        $totalActiveCharged = 0;

        // Group payments by policy to aggregate data
        $paymentsByPolicy = $paidPayments->groupBy('policy_id');

        Log::info("Processing payments for " . $paymentsByPolicy->count() . " policies");

        foreach ($paymentsByPolicy as $policyId => $payments) {
            $policy = $payments->first()->policy;

            if (!$policy || !$policy->insuranceType) {
                Log::error("Policy ID {$policyId} está sem tipo de seguro definido. Ignorando.");
                continue;
            }

            // First-year commission is one-time in the start month only.
            // Only include policies that STARTED in the target month.
            // 12+ month policies are handled by calculateTotalToReceiveFromWallet() (WP type).
            $policyStart = $policy->start_date ? Carbon::parse($policy->start_date) : null;
            if (!$policyStart || $policyStart->year !== $this->date->year || $policyStart->month !== $this->date->month) {
                continue;
            }

            $insuranceSlug = $policy->insuranceType->slug;
            $policyCharged = $payments->sum('premium_commercial');

            // Use LF's configured commission rates (NOT RVS commission_amount)
            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $apiAt = $policy->apiAt($this->date);
            $policyAPI = $policy->totalApiAt($this->date);
            $policyCommission = $policy->getTotalCommissionAt($this->date, $commissionRates['base'], $commissionRates['complementary']);

            $totalCommission += $policyCommission;
            $totalAPI += $policyAPI;
            $totalActiveCharged += $policyCharged;

            // Rappel uses annualized API (thresholds designed for annual values)
            $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
            if ($allowedForRappel) {
                $totalAPIForRappel += $policyAPI;
            }

            Log::info("Policy {$policy->number} -> API: €{$policyAPI}, Charged: €{$policyCharged}, Commission: €{$policyCommission} (base {$commissionRates['base']}, comp {$commissionRates['complementary']}), Insurance: {$policy->insuranceType->name}");

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policyAPI,
                'total_commission' => $policyCommission,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $commissionRates['base'],
                'base_commission' => $policy->getBaseCommissionAt($this->date, $commissionRates['base']),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $commissionRates['complementary'],
                'complementary_commission' => $policy->getComplementaryCommissionAt($this->date, $commissionRates['complementary']),
            ];

            $personalMonth->addActivePolicy($policySummary);
        }

        // Also include policies that started in the target month but have no payment yet.
        // Annual upfront model: commission is due at policy start, not at first receipt.
        $processedPolicyIds = $paymentsByPolicy->keys()->toArray();
        $missingPolicies = $this->consultant->policies()
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where('is_reactivated', false)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->whereNotIn('id', $processedPolicyIds)
            ->with(['insuranceType', 'paymentSplitting'])
            ->get();

        if ($missingPolicies->isNotEmpty()) {
            Log::info("Found {$missingPolicies->count()} additional policies started in {$this->month}/{$this->year} without paid payments");
        }

        foreach ($missingPolicies as $policy) {
            if (!$policy->insuranceType) {
                continue;
            }

            $policyStartDate = $policy->start_date ? Carbon::parse($policy->start_date) : $this->date;
            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $apiAt = $policy->apiAt($policyStartDate);
            $policyAPI = $policy->totalApiAt($policyStartDate);
            $policyCommission = $policy->getTotalCommissionAt($policyStartDate, $commissionRates['base'], $commissionRates['complementary']);
            $policyCharged = $policy->getTotalChargedAmountAt($policyStartDate);

            $totalCommission += $policyCommission;
            $totalAPI += $policyAPI;
            $totalActiveCharged += $policyCharged;

            $insuranceSlug = $policy->insuranceType->slug;
            if (in_array($insuranceSlug, $allowedRappelSlugs)) {
                $totalAPIForRappel += $policyAPI;
            }

            Log::info("Policy {$policy->number} (no payment yet) -> API: €{$policyAPI}, Commission: €{$policyCommission}");

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policyAPI,
                'total_commission' => $policyCommission,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($policyStartDate),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $commissionRates['base'],
                'base_commission' => $policy->getBaseCommissionAt($policyStartDate, $commissionRates['base']),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($policyStartDate),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $commissionRates['complementary'],
                'complementary_commission' => $policy->getComplementaryCommissionAt($policyStartDate, $commissionRates['complementary']),
            ];

            $personalMonth->addActivePolicy($policySummary);
        }

        $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;

        $personalMonth->active_api = $totalAPI;
        $personalMonth->active_charged = $totalActiveCharged;
        $personalMonth->bonus_receivable = $rappelToReceive;
        $personalMonth->commission_receivable = $totalCommission + $rappelToReceive;

        return [$totalAPI, $totalCommission + $rappelToReceive, $totalActiveCharged];
    }


    public function calculateRappel(float $totalApi): float
    {
        if ($totalApi == 0) {
            return 0;
        }

        $rappelTiers = CommissionSetting::getRappelTiers('Consultant');

        if (empty($rappelTiers)) {
            return 0;
        }

        return collect($rappelTiers)
            ->filter(fn($value, $key) => $totalApi >= $key)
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

    /**
     * Calculate total API eligible for rapel in a given month (for rapel recalculation)
     * This handles both payment-based and policy-based scenarios
     * 
     * @param int $month The month to calculate for
     * @param int $year The year to calculate for
     * @param Policy|null $excludePolicy Policy to exclude from calculation (for "new" total)
     * @param bool $includeCancelled Whether to include policies that were cancelled later (for "original" total)
     */
    private function calculateTotalAPIForRappelInMonth(int $month, int $year, ?Policy $excludePolicy = null, bool $includeCancelled = false): float
    {
        $targetDate = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('Consultant');
        
        // Try payment-based calculation first
        $paidPayments = \App\Models\PolicyPayment::whereHas('policy', function ($query) use ($excludePolicy) {
                $query->where('user_id', $this->consultant->id);
                if ($excludePolicy) {
                    $query->where('id', '!=', $excludePolicy->id);
                }
            })
            ->with(['policy', 'policy.insuranceType'])
            ->where('payment_status', 'paid')
            ->whereYear('payment_date', $targetDate->year)
            ->whereMonth('payment_date', $targetDate->month)
            ->get();

        if (!$paidPayments->isEmpty()) {
            $totalAPIForRappel = 0;
            $paymentsByPolicy = $paidPayments->groupBy('policy_id');
            
            foreach ($paymentsByPolicy as $policyId => $payments) {
                $policy = $payments->first()->policy;
                if (!$policy || !$policy->insuranceType) {
                    continue;
                }
                
                $insuranceSlug = $policy->insuranceType->slug;
                if (in_array($insuranceSlug, $allowedRappelSlugs)) {
                    $totalAPIForRappel += $payments->sum('premium_commercial');
                }
            }
            
            return $totalAPIForRappel;
        }
        
        // Fallback to policy-based calculation
        $query = $this->consultant->policies()
            ->whereYear('start_date', $targetDate->year)
            ->whereMonth('start_date', $targetDate->month);
        
        // If including cancelled policies (for original calculation), don't filter by cancel_date
        // Otherwise, only include policies that were active at the target date
        if (!$includeCancelled) {
            $query->where('is_reactivated', false)
                ->where(function ($q) use ($targetDate) {
                    $q->whereNull('cancel_date')
                        ->orWhere('cancel_date', '>', $targetDate);
                });
        } else {
            // Even when including cancelled, exclude reactivated policies
            $query->where('is_reactivated', false);
        }
        
        $policies = $query->with(['insuranceType'])->get();
        
        if ($excludePolicy) {
            $policies = $policies->reject(fn($p) => $p->id === $excludePolicy->id);
        }
        
        $totalAPIForRappel = 0;
        foreach ($policies as $policy) {
            if (!$policy->insuranceType) {
                continue;
            }
            
            $insuranceSlug = $policy->insuranceType->slug;
            if (in_array($insuranceSlug, $allowedRappelSlugs)) {
                $totalAPIForRappel += $policy->totalAPI();
            }
        }
        
        return $totalAPIForRappel;
    }

    public function calculateTotalCancelledInMonth()
    {
        $totalCommissionToReturn = 0;
        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;
        $totalBonusRefund = 0;

        $personalMonth = $this->commissionsSummary->getPersonal();

        // Get cancelled payments whose policy's cancellation_cycle matches this commission cycle.
        // We filter by the policy's cycle stamp (set when imported), not the payment's due_date.
        $cancelledPayments = \App\Models\PolicyPayment::whereHas('policy', function ($query) {
                $query->where('user_id', $this->consultant->id)
                    ->where('cancellation_cycle_year', $this->date->year)
                    ->where('cancellation_cycle_month', $this->date->month);
            })
            ->with(['policy', 'policy.insuranceType', 'policy.paymentSplitting'])
            ->where('payment_status', 'cancelled')
            ->get();

        if ($cancelledPayments->isEmpty()) {
            Log::info("No cancelled payments found for month {$this->month}/{$this->year}");
            return [0, 0, 0];
        }

        Log::info("Found {$cancelledPayments->count()} cancelled payments in month {$this->month}/{$this->year}");

        // Group cancelled payments by policy
        $paymentsByPolicy = $cancelledPayments->groupBy('policy_id');
        $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('Consultant');

        foreach ($paymentsByPolicy as $policyId => $payments) {
            $policy = $payments->first()->policy;

            if (!$policy || !$policy->insuranceType) {
                Log::error("Policy ID {$policyId} está sem dados ou tipo de seguro definido. Ignorando.");
                continue;
            }

            // Decide first-year vs wallet cancellation based on age AT THE CANCEL DATE,
            // not at the target commission month. A policy cancelled at 11 months stays
            // first-year even if we process it later.
            $startDate = Carbon::parse($policy->start_date);
            $cancelDate = $policy->cancel_date ? Carbon::parse($policy->cancel_date) : $this->date;
            if ($policy->start_date && $startDate->diffInMonths($cancelDate) >= 12) {
                continue;
            }

            // Calculate clawback: annual_commission × months_remaining / 12
            // Use the rate that was in force WHEN THE POLICY WAS SOLD (start_date) —
            // the refund must match what was originally paid to the agent.
            $commissionRates = $this->getCommissionRatesForPolicy($policy, $startDate);
            $policyAPI = $policy->totalApiAt($this->date);
            $apiAt = $policy->apiAt($this->date);
            $annualCommission = $policy->getTotalCommissionAt($this->date, $commissionRates['base'], $commissionRates['complementary']);
            $monthsCompleted = min(12, max(1, (int) floor($startDate->diffInMonths($cancelDate))));
            $monthsRemaining = 12 - $monthsCompleted;
            $proportionalFactor = $monthsRemaining / 12;

            $policyCommissionToReturn = round($annualCommission * $proportionalFactor, 2);

            $totalCommissionToReturn += $policyCommissionToReturn;
            $totalAPICancelled += $policyAPI;
            $totalCancelledCharged += $payments->sum('premium_commercial');

            // Calculate rappel refund proportionally
            $insuranceSlug = $policy->insuranceType->slug;
            $eligibleForRappel = in_array($insuranceSlug, $allowedRappelSlugs);

            if ($eligibleForRappel && $policy->start_date) {
                $originalMonth = $startDate->month;
                $originalYear = $startDate->year;

                $originalTotalAPIForRappel = $this->calculateTotalAPIForRappelInMonth($originalMonth, $originalYear, null, true);
                $newTotalAPIForRappel = $this->calculateTotalAPIForRappelInMonth($originalMonth, $originalYear, $policy, false);

                $originalRappel = $this->calculateRappel($originalTotalAPIForRappel);
                $newRappel = $this->calculateRappel($newTotalAPIForRappel);

                $rappelRefund = round(($originalRappel - $newRappel) * $proportionalFactor, 2);

                if ($rappelRefund > 0) {
                    $totalBonusRefund += $rappelRefund;
                    Log::info("Policy {$policy->number} -> Rappel refund: €{$rappelRefund} (proportional {$proportionalFactor})");
                }
            }

            Log::info("Policy {$policy->number} -> Annual comm: €{$annualCommission}, Months completed: {$monthsCompleted}, Remaining: {$monthsRemaining}, Clawback: €{$policyCommissionToReturn}");

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policyAPI,
                'total_commission' => $policyCommissionToReturn,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $commissionRates['base'],
                'base_commission' => round($apiAt['base_api'] * $commissionRates['base'] * $proportionalFactor, 2),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $commissionRates['complementary'],
                'complementary_commission' => round($apiAt['complementary_api'] * $commissionRates['complementary'] * $proportionalFactor, 2),
                'months_paid' => $monthsCompleted
            ];
            $personalMonth->addCancelledPolicy($policySummary);
        }

        $personalMonth->cancelled_api = $totalAPICancelled;
        $personalMonth->cancelled_charged = $totalCancelledCharged;
        $personalMonth->commission_refund = $totalCommissionToReturn;
        $personalMonth->bonus_refund = $totalBonusRefund;

        if ($totalBonusRefund > 0) {
            Log::info("Total rapel refund for cancelled policies: €{$totalBonusRefund}");
        }

        return [$totalAPICancelled, $totalCommissionToReturn, $totalCancelledCharged];
    }

    public function calculateRoyal(float $totalDeedAmount): float
    {
        if ($totalDeedAmount == 0) {
            return 0;
        }

        $royalConfig = CommissionSetting::getRoyalConfig('Consultant');
        $royalValues = $royalConfig['values'] ?? [];

        if (empty($royalValues)) {
            return 0;
        }

        return collect($royalValues)
            ->filter(fn($value, $key) => $totalDeedAmount >= $key)
            ->max() ?? 0;
    }

    public function calculateTotalToReceiveFromFundingsInMonth()
    {
        $royalConfig = CommissionSetting::getRoyalConfig('Consultant');

        // Get the "funding-deeded" status ID
        $deededStatus = \App\Models\ProposalStatus::where('slug', 'funding-deeded')->first();

        if (!$deededStatus) {
            Log::warning("Funding deeded status not found");
            return;
        }

        // Find fundings where the proposal status changed to "funding-deeded" in this month
        // We check ProposalStatusHistory to see when the status changed to "funding-deeded"
        $fundings = $this->consultant->fundings()
            ->whereHas('proposal.proposalStatusHistory', function ($query) use ($deededStatus) {
                $query->where('proposal_status_id', $deededStatus->id)
                    ->whereYear('created_at', $this->date->year)
                    ->whereMonth('created_at', $this->date->month);
            })
            ->get();

        if ($fundings->isEmpty()) {
            return;
        }
        $personalFunding = $this->commissionsSummary->getPersonalFunding();

        $totalAmountInFundings = $fundings->sum(fn($funding) => $funding->deed_amount);

        $percentageToReceive = $totalAmountInFundings <= $royalConfig['threshold'] ? $royalConfig['percentage_below'] : $royalConfig['percentage_qualified'];

        $totalCommissionToReceive = 0.;
        $totalDeedAmount = 0.;
        foreach ($fundings as $funding) {
            $commissionForFunding = round($percentageToReceive * $funding->deed_amount, 2);

            $totalDeedAmount += $funding->deed_amount;
            $totalCommissionToReceive = round($totalCommissionToReceive + $commissionForFunding, 2);

            $fundingSummary = [
                'funding' => $funding,
                'commission_rate' => $percentageToReceive,
                'commission' => $commissionForFunding,
            ];
            $personalFunding->addFunding($fundingSummary);
        }


        $needsRoyalCalculation = $percentageToReceive == $royalConfig['percentage_qualified'];
        $royalToReceive = $needsRoyalCalculation ? $this->calculateRoyal($totalAmountInFundings) : 0.;

        $personalFunding->commission_receivable = $totalCommissionToReceive + $royalToReceive;
        $personalFunding->total_deed_amount = $totalDeedAmount;
        $personalFunding->royal_receivable = $royalToReceive;
    }


    public function calculate()
    {
        $walletUnlockVerifier = new ConsultantWalletUnlock(
            $this->consultant,
            $this->month,
            $this->year
        );
        $unlockResult = $walletUnlockVerifier->verify();

        Log::info("\n--------------------------------------------------");
        $this->calculateTotalToReceiveInMonth();
        $this->calculateTotalCancelledInMonth();
        $this->calculateTotalToReceiveFromFundingsInMonth();


        $personalMonth = $this->commissionsSummary->getPersonal();

        Log::info("Total apólices criadas no mês: {$personalMonth->nrActivePolicies()}");
        Log::info("Total API no mês: {$personalMonth->active_api}");
        Log::info("Rappel a receber sobre o API no mês: {$personalMonth->bonus_receivable}");
        Log::info("Total comissão a receber mês {$personalMonth->commission_receivable}");
        Log::info("Total activo cobrado no mês: {$personalMonth->active_charged}");

        Log::info("Total apólices canceladas no mês: {$personalMonth->nrCancelledPolicies()}");
        Log::info("Total API cancelado mês: {$personalMonth->cancelled_api}");
        Log::info("Total cobrado de cancelados: {$personalMonth->cancelled_charged}");
        Log::info("Total comissão a devolver no mês: {$personalMonth->commission_refund}");
        Log::info("Total rapel a devolver no mês: {$personalMonth->bonus_refund}");


        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        [$totalPoliciesGlobalWallet, $totalAPIGlobalWallet] = $this->calculateGlobalWalletInAPI();
        $personalWallet->active_api = $totalAPIGlobalWallet;
        Log::info("Total carteira global in API: {$personalWallet->active_api}");
        Log::info("Total apólices na carteira global: {$totalPoliciesGlobalWallet}");
        $this->calculateCancelledGlobalWalletInAPI();

        Log::info("Total cancelado da carteira global em API: {$personalWallet->cancelled_api}");
        Log::info("Total apólices canceladas da carteira global: {$personalWallet->nrCancelledPolicies()}");
        Log::info("Total comissão a devolver da carteira: {$personalWallet->commission_refund}");

        $this->calculateTotalToReceiveFromWallet();

        Log::info("Total comissão a receber carteira: {$personalWallet->commission_receivable}");
        Log::info("Total cobrado da carteira: {$personalWallet->active_charged}");

        $totalAPI = $personalMonth->active_api;


        $personalFunding = $this->commissionsSummary->getPersonalFunding();

        $grossCommission = round(
            $personalMonth->commission_receivable - $personalMonth->commission_refund - $personalMonth->bonus_refund
            + $personalWallet->commission_receivable - $personalWallet->commission_refund
            + $personalFunding->commission_receivable,
            2
        );

        $this->commissionsSummary->total_api = round($totalAPI, 2);
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = round($personalMonth->commission_refund + $personalWallet->commission_refund, 2);
        $this->commissionsSummary->total_charged = round($personalMonth->active_charged - $personalMonth->cancelled_charged, 2);

        if ($grossCommission >= 0) {
            $retentionFundCommission = BaseCommissionCalculator::computeRetentionFund($grossCommission, $this->consultant->id, $this->month, $this->year, $this->date);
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
