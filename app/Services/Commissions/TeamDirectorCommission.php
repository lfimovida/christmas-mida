<?php

namespace App\Services\Commissions;

use App\Models\CommissionSetting;
use App\Models\Funding;
use App\Models\Policy;
use App\Models\RoleHistory;
use App\Models\User;
use App\Services\WalletUnlock\ConsultantWalletUnlock;
use App\Services\WalletUnlock\TeamDirectorWalletUnlock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Services\Commissions\CommissionSummary;


class TeamDirectorCommission implements CommissionInterface
{
    protected User $teamDirector;
    protected $month;
    protected $year;
    protected Carbon $date;
    protected CommissionSummary $commissionsSummary;
    protected $teamSubordinateIds;

    public function __construct(User $teamDirector, $month, $year)
    {
        $this->teamDirector = $teamDirector;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
        // Cache subordinate IDs using supervision history for the target date
        $this->teamSubordinateIds = $teamDirector->subordinatesAt($this->date)->pluck('id')->toArray();
    }

    /**
     * Drop people the calculator above has already walked (LF-100119). Only a
     * cycle in the supervision data puts them in this team, and counting them
     * would bring a director's own production back as his team production.
     */
    public function excludeFromTeam(array $userIds): void
    {
        $alreadyWalked = array_values(array_intersect($this->teamSubordinateIds, $userIds));
        if (empty($alreadyWalked)) {
            return;
        }

        Log::warning("Supervision cycle: team director #{$this->teamDirector->id} has already walked #" . implode(', #', $alreadyWalked) . " in their team at {$this->date->toDateString()} — skipped (LF-100119).");
        $this->teamSubordinateIds = array_values(array_diff($this->teamSubordinateIds, $userIds));
    }

    private function getCommissionRatesForPolicy(Policy $policy, ?Carbon $at = null)
    {
        // For active commissions use target-month rates. For cancellation refunds
        // pass $policy->start_date so we refund at the historical rate that was paid.
        $policyDate = $policy->start_date ? Carbon::parse($policy->start_date) : $this->date;
        $roleAtPolicyDate = RoleHistory::roleAt($this->teamDirector, $policyDate) ?? 'TeamDirector';
        $date = $at ?? $this->date;
        $rates = CommissionSetting::getInsuranceRates('first_year', $roleAtPolicyDate, $policy->insuranceType->slug, $date);

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
        ];
    }

    private function getWalletCommissionRatesForPolicy(Policy $policy, ?Carbon $at = null)
    {
        $date = $at ?? $this->date;
        $rates = CommissionSetting::getInsuranceRates('wallet', 'TeamDirector', $policy->insuranceType->slug, $date);
        $extraRates = CommissionSetting::getWalletExtraRates('TeamDirector', $policy->insuranceType->slug, $date);

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
            'extra_base' => $extraRates['extra_base_commission'],
            'extra_complementary' => $extraRates['extra_complementary_commission'],
        ];
    }

    private function teamPolicies()
    {
        $query = Policy::whereIn('user_id', $this->teamSubordinateIds)
            ->with('insuranceType', 'paymentSplitting', 'user', 'priceHistory')
            ->where('start_date', '<=', $this->date);

        // Only bound by the team-unlock date when it's actually set. A null
        // team_unlock_start_date (e.g. a credit-only TeamDirector under a Gestor(a)
        // de Crédito, who never went through wallet unlock) previously made this
        // `where('start_date', '>=', null)` throw "Illegal operator and value
        // combination", crashing commission generation. With no lower bound the
        // query simply considers all of the team's policies up to $this->date.
        if ($this->teamDirector->team_unlock_start_date !== null) {
            $query->where('start_date', '>=', $this->teamDirector->team_unlock_start_date);
        }

        return $query;
    }

    private function teamFundings()
    {
        return Funding::whereIn('user_id', $this->teamSubordinateIds)
            ->with('user');
    }

    public function calculateGlobalWalletAPI()
    {
        $policies = $this->teamPolicies()
            ->where('is_reactivated', false)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();

        $totalApi = $policies->sum(fn($policy) => $policy->totalApiAt($this->date));
        return [$policies->count(), $totalApi];
    }

    public function calculateCancelledGlobalWalletAPI()
    {
        $policies = $this->teamPolicies()
            ->where('cancel_date', '<', $this->date)->get();

        if ($policies->isEmpty()) {
            return [0, 0];
        }
        $teamWallet = $this->commissionsSummary->getTeamWallet();

        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;
        $totalCommissionRefund = 0;

        foreach ($policies as $policy) {
            // Cancellation cycle (when we processed it) drives the deduction month,
            // not the actual cancel_date set by Real Vida.
            $cancelledThisMonth = $policy->cancellation_cycle_year == $this->date->year &&
                $policy->cancellation_cycle_month == $this->date->month;

            // "Was in wallet" measured at the cancel date (not at target month).
            $startDate = Carbon::parse($policy->start_date);
            $cancelDate = $policy->cancel_date ? Carbon::parse($policy->cancel_date) : $this->date;
            $wasInWallet = $startDate->diffInMonths($cancelDate) >= 12;

            $commissionRefund = 0;
            $baseRate = 0;
            $complementaryRate = 0;
            $apiAt = $policy->apiAt($cancelDate);

            if ($cancelledThisMonth && $wasInWallet && $this->teamDirector->team_wallet_unlocked) {
                // Use the wallet rate in force at the policy's start_date so the refund
                // matches the historical team wallet rate that was actually paid.
                $commissionRates = $this->getWalletCommissionRatesForPolicy($policy, $startDate);
                $baseRate = $commissionRates['base'];
                $complementaryRate = $commissionRates['complementary'];
                $extraBaseRate = $commissionRates['extra_base'];
                $extraComplementaryRate = $commissionRates['extra_complementary'];

                $consultantWalletIsNotUnlocked = !$policy->user->wallet_unlocked &&
                    Carbon::parse($policy->start_date)->isBefore(Carbon::parse($policy->user->unlock_start_date));

                $totalBaseRate = $consultantWalletIsNotUnlocked ? $baseRate + $extraBaseRate : $baseRate;
                $totalComplementaryRate = $consultantWalletIsNotUnlocked ? $complementaryRate + $extraComplementaryRate : $complementaryRate;

                $commissionRefund = $policy->getWalletTotalCommissionAt($cancelDate, $totalBaseRate, $totalComplementaryRate);
                $totalCommissionRefund += $commissionRefund;

                Log::info("Team wallet refund for cancelled policy {$policy->number}: €{$commissionRefund}");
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
            $teamWallet->addCancelledPolicy($policySummary);
            $totalAPICancelled += $policy->totalApiAt($cancelDate);
            $totalCancelledCharged += $policy->getTotalChargedAmountAt($cancelDate);
        }

        $teamWallet->cancelled_api = $totalAPICancelled;
        $teamWallet->cancelled_charged = $totalCancelledCharged;
        $teamWallet->commission_refund = $totalCommissionRefund;

        return [$policies->count(), $totalAPICancelled];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->teamDirector->team_wallet_unlocked) {
            return;
        }

        $policies = $this->teamPolicies()
            ->whereNull('cancel_date')
            ->where('is_reactivated', false)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = $policy->getSplittingFactorForMonthsToPay();
                return Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

        if ($policies->isEmpty()) {
            return;
        }

        $teamWallet = $this->commissionsSummary->getTeamWallet();
        $totalBaseComplementaryToReceive = 0;
        $totalExtraToReceiveForLockedWallets = 0;
        $totalCommission = 0;
        $totalCharged = 0;
        $totalAPI = 0;

        foreach ($policies as $policy) {
            // Calculate base and complementary commission using historical prices at commission month
            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);
            $totalCharged += $policy->getTotalChargedAmountAt($this->date);
            $totalAPI += $policy->totalApiAt($this->date);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $extraBaseCommissionRate = $commissionRates['extra_base'];
            $extraComplementaryCommissionRate = $commissionRates['extra_complementary'];
            $apiAt = $policy->apiAt($this->date);

            $consultantWalletIsNotUnlocked = !$policy->user->wallet_unlocked &&
                Carbon::parse($policy->start_date)->isBefore(Carbon::parse($policy->user->unlock_start_date));

            $totalBaseCommissionRate = $consultantWalletIsNotUnlocked ? $baseCommissionRate + $extraBaseCommissionRate : $baseCommissionRate;
            $totalComplementaryCommissionRate = $consultantWalletIsNotUnlocked ? $complementaryCommissionRate + $extraComplementaryCommissionRate : $complementaryCommissionRate;

            $commission = $policy->getWalletTotalCommissionAt($this->date, $totalBaseCommissionRate, $totalComplementaryCommissionRate);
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

            $teamWallet->addActivePolicy($policySummary);
        }

        $teamWallet->active_api = $totalAPI;
        $teamWallet->active_charged = $totalCharged;
        $teamWallet->commission_receivable = $totalCommission;

        return [$totalBaseComplementaryToReceive, $totalExtraToReceiveForLockedWallets];
    }


    public function calculateTotalToReceiveInMonth()
    {
        $teamMonth = $this->commissionsSummary->getTeam();

        // Get subordinate user IDs only (NOT the director — their own policies
        // are handled by ConsultantCommission in the Personal (P) section)
        $subordinateIds = $this->teamSubordinateIds;

        // Get paid payments for this month from policy_payments table
        $paidPayments = \App\Models\PolicyPayment::whereHas('policy', function ($query) use ($subordinateIds) {
                $query->whereIn('user_id', $subordinateIds);
            })
            ->with(['policy', 'policy.insuranceType', 'policy.paymentSplitting'])
            ->where('payment_status', 'paid')
            ->whereYear('payment_date', $this->date->year)
            ->whereMonth('payment_date', $this->date->month)
            ->get();

        if ($paidPayments->isEmpty()) {
            Log::info("No paid team payments found for month {$this->month}/{$this->year}");
            
            // FALLBACK: Use policies directly as if PolicyPayment didn't exist
            // This calculates commissions based on policy start_date matching the target month
            // Uses first-year commission rates from config, just like the original system would
            Log::info("Using policy-based calculation (no PolicyPayment records) for month {$this->month}/{$this->year}");
            
            // Get policies from subordinates and the director that started in this month
            $policies = Policy::whereIn('user_id', $subordinateIds)
                ->whereYear('start_date', $this->date->year)
                ->whereMonth('start_date', $this->date->month)
                ->where('is_reactivated', false)
                ->where(function ($query) {
                    $query->whereNull('cancel_date')
                        ->orWhere('cancel_date', '>', $this->date);
                })
                ->with(['insuranceType', 'paymentSplitting', 'user', 'priceHistory'])
                ->get();

            if ($policies->isEmpty()) {
                Log::info("No team policies found for month {$this->month}/{$this->year}");
                return [0, 0, 0];
            }
            
            Log::info("Found {$policies->count()} team policies for month {$this->month}/{$this->year} (using policy data directly)");
            
            $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('TeamDirector');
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

                // Calculate using historical API values at start date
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

                Log::info("Team Policy {$policy->number} -> API: €{$policyAPI}, Commission: €{$policyCommission}, Charged: €{$policyCharged}, Insurance: {$policy->insuranceType->name}");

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

                $teamMonth->addActivePolicy($policySummary);
            }
            
            // Calculate rappel bonus if applicable
            $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;
            
            // Set summary totals
            $teamMonth->active_api = $totalAPI;
            $teamMonth->active_charged = $totalActiveCharged;
            $teamMonth->bonus_receivable = $rappelToReceive;
            $teamMonth->commission_receivable = $totalCommission + $rappelToReceive;
            
            Log::info("Team policy-based calculation complete: API={$totalAPI}, Commission={$totalCommission}, Rappel={$rappelToReceive}, Charged={$totalActiveCharged}");
            
            return [$totalAPI, $totalCommission + $rappelToReceive, $totalActiveCharged];
        }

        Log::info("Found {$paidPayments->count()} paid team payments in month {$this->month}/{$this->year}");

        $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('TeamDirector');

        $totalCommission = 0;
        $totalAPIForRappel = 0;
        $totalAPI = 0;
        $totalActiveCharged = 0;

        // Group payments by policy to aggregate data
        $paymentsByPolicy = $paidPayments->groupBy('policy_id');

        Log::info("Processing team payments for " . $paymentsByPolicy->count() . " policies");

        foreach ($paymentsByPolicy as $policyId => $payments) {
            $policy = $payments->first()->policy;

            if (!$policy || !$policy->insuranceType) {
                Log::error("Policy ID {$policyId} está sem tipo de seguro definido. Ignorando.");
                continue;
            }

            // First-year commission is one-time in the start month only.
            // Only include policies that STARTED in the target month.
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

            // Rappel uses annualized API
            $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
            if ($allowedForRappel) {
                $totalAPIForRappel += $policyAPI;
            }

            Log::info("Team Policy {$policy->number} -> API: €{$policyAPI}, Charged: €{$policyCharged}, Commission: €{$policyCommission} (base {$commissionRates['base']}, comp {$commissionRates['complementary']}), Insurance: {$policy->insuranceType->name}");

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

            $teamMonth->addActivePolicy($policySummary);
        }

        // Also include team policies that started in the target month but have no payment yet.
        // Annual upfront model: commission is due at policy start, not at first receipt.
        $processedPolicyIds = $paymentsByPolicy->keys()->toArray();
        $missingPolicies = Policy::whereIn('user_id', $subordinateIds)
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where('is_reactivated', false)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->whereNotIn('id', $processedPolicyIds)
            ->with(['insuranceType', 'paymentSplitting', 'user', 'priceHistory'])
            ->get();

        if ($missingPolicies->isNotEmpty()) {
            Log::info("Found {$missingPolicies->count()} additional team policies started in {$this->month}/{$this->year} without paid payments");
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

            Log::info("Team Policy {$policy->number} (no payment yet) -> API: €{$policyAPI}, Commission: €{$policyCommission}");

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

            $teamMonth->addActivePolicy($policySummary);
        }

        $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;

        $teamMonth->active_api = $totalAPI;
        $teamMonth->active_charged = $totalActiveCharged;
        $teamMonth->bonus_receivable = $rappelToReceive;
        $teamMonth->commission_receivable = $totalCommission + $rappelToReceive;

        return [$totalAPI, $totalCommission + $rappelToReceive, $totalActiveCharged];
    }


    public function calculateRappel(float $totalApi)
    {
        if ($totalApi == 0) {
            return 0;
        }

        $rappelTiers = CommissionSetting::getRappelTiers('TeamDirector');

        if (empty($rappelTiers)) {
            return 0;
        }

        return collect($rappelTiers)
            ->filter(fn($value, $key) => $totalApi >= (float) $key)
            ->max() ?? 0;
    }


    /**
     * Calculate total API eligible for rapel in a given month (for rapel recalculation)
     * This handles both payment-based and policy-based scenarios for team policies
     * 
     * @param int $month The month to calculate for
     * @param int $year The year to calculate for
     * @param Policy|null $excludePolicy Policy to exclude from calculation (for "new" total)
     * @param bool $includeCancelled Whether to include policies that were cancelled later (for "original" total)
     */
    private function calculateTotalAPIForRappelInMonth(int $month, int $year, ?Policy $excludePolicy = null, bool $includeCancelled = false): float
    {
        $targetDate = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $allowedRappelSlugs = CommissionSetting::getRappelInsuranceSlugs('TeamDirector');
        
        // Get all subordinate user IDs for the team director (from supervision history)
        $subordinateIds = array_merge($this->teamSubordinateIds, [$this->teamDirector->id]);

        // Try payment-based calculation first
        $paidPayments = \App\Models\PolicyPayment::whereHas('policy', function ($query) use ($subordinateIds, $excludePolicy) {
                $query->whereIn('user_id', $subordinateIds);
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
        $query = Policy::whereIn('user_id', $subordinateIds)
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
        
        $policies = $query->with(['insuranceType', 'priceHistory'])->get();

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
                $totalAPIForRappel += $policy->totalApiAt($targetDate);
            }
        }
        
        return $totalAPIForRappel;
    }

    public function calculateTotalCancelledInMonth()
    {
        // Filter first-year candidates by measuring age at the cancel date — a policy
        // cancelled at <12 months stays a first-year cancellation even if processed later.
        $policies = $this->teamPolicies()
            ->whereNotNull('cancel_date')
            ->where('cancellation_cycle_year', $this->date->year)
            ->where('cancellation_cycle_month', $this->date->month)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, cancel_date) + 1 < 13')
            ->get();

        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        $teamMonth = $this->commissionsSummary->getTeam();
        $totalCommissionToReturn = 0;
        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;
        $totalBonusRefund = 0;
        $rappelCancelledPolicies = [];

        foreach ($policies as $policy) {
            $cancelDate = $policy->cancel_date ? Carbon::parse($policy->cancel_date) : $this->date;
            $startDate = Carbon::parse($policy->start_date);
            $apiAt = $policy->apiAt($cancelDate);
            $cancelledApi = $policy->totalApiAt($cancelDate);
            $totalAPICancelled += $cancelledApi;

            // Proportional clawback: unused months of the annual period.
            // floor() so a partial month does not count as fully paid (Carbon 3
            // diffInMonths returns a float) — matches the Consultant path and
            // reflects only the whole months whose receipts were actually paid.
            // Prefer the real number of paid months (RVS receipts); the old
            // date arithmetic remains only as a fallback for legacy policies
            // without imported receipt data.
            $monthsCompleted = BaseCommissionCalculator::monthsCompletedForCancellation($policy, $this->date);
            $monthsRemaining = max(0, 12 - $monthsCompleted);

            // Use the team rate in force WHEN THE POLICY WAS SOLD so the refund matches
            // what was originally paid at that historical rate.
            $commissionRates = $this->getCommissionRatesForPolicy($policy, $startDate);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $commissionToReturn = $policy->getTotalCommissionToReturnAt($cancelDate, $baseCommissionRate, $complementaryCommissionRate, $monthsRemaining);
            $totalCommissionToReturn += $commissionToReturn;

            $totalCancelledCharged += $policy->getTotalChargedAmountAt($cancelDate);
            $proportionalFactor = $monthsRemaining / 12;

            // Rappel clawback is computed AFTER the loop for all cancelled
            // policies at once (per emission month, award basis) — see
            // rappelRefundForCancelledPolicies().
            $rappelCancelledPolicies[] = $policy;

            Log::info("Team Policy {$policy->number} -> Months completed: {$monthsCompleted}, Clawback: €{$commissionToReturn}");

            $policySummary = [
                'policy' => $policy,
                'total_api' => $cancelledApi,
                'total_commission' => $commissionToReturn,
                'charged_base_ammount' => $policy->getChargedBaseAmountAt($cancelDate),
                'base_api' => $apiAt['base_api'],
                'base_rate' => $baseCommissionRate,
                'base_commission' => round($apiAt['base_api'] * $baseCommissionRate * $proportionalFactor, 2),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($cancelDate),
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => $complementaryCommissionRate,
                'complementary_commission' => round($apiAt['complementary_api'] * $complementaryCommissionRate * $proportionalFactor, 2),
                'months_paid' => $monthsCompleted
            ];

            $teamMonth->addCancelledPolicy($policySummary);
        }

        $teamMonth->cancelled_api = $totalAPICancelled;
        $teamMonth->cancelled_charged = $totalCancelledCharged;
        $teamMonth->commission_refund = $totalCommissionToReturn;
        $totalBonusRefund += BaseCommissionCalculator::rappelRefundForCancelledPolicies($this->teamDirector, $rappelCancelledPolicies, 'TeamDirector');
        $teamMonth->bonus_refund = $totalBonusRefund;

        if ($totalBonusRefund > 0) {
            Log::info("Total rapel refund for cancelled team policies: €{$totalBonusRefund}");
        }

        return [$policies->count(), $totalAPICancelled, $totalCommissionToReturn];
    }

    /**
     * Reactivation compensation (LF-150) for the team: the director holds their
     * own 'C' rows for subordinates' first-year cancellations, so when one of
     * those subordinate policies is reactivated the director's net devolution is
     * credited back as an 'R' row on the team (T) section. Mirrors the personal
     * path in ConsultantCommission::calculateReversalsForReactivatedInMonth.
     *
     * Candidates come from the reactivation timeline (a 'reactivated'
     * PolicyStatusHistory event on a currently-active subordinate policy), not
     * the is_reactivated cache — so repeat cancel/reactivate cycles each settle.
     */
    public function calculateTeamReversalsInMonth(): void
    {
        if (empty($this->teamSubordinateIds)) {
            return;
        }

        $teamMonth = $this->commissionsSummary->getTeam();

        $reactivated = Policy::whereIn('user_id', $this->teamSubordinateIds)
            ->whereNull('cancel_date')
            ->whereHas('statusHistory', fn ($q) => $q->where('status', 'reactivated'))
            ->with(['insuranceType', 'paymentSplitting', 'priceHistory'])
            ->get();

        if ($reactivated->isEmpty()) {
            return;
        }

        $reversals = BaseCommissionCalculator::reversalsForReactivatedPolicies(
            $this->teamDirector, $reactivated, (int) $this->month, (int) $this->year
        );

        if (empty($reversals)) {
            return;
        }

        $totalReversal = 0.0;
        $rappelPolicies = [];

        foreach ($reversals as $reversal) {
            $policy = $reversal['policy'];
            $net = $reversal['net'];
            $totalReversal += $net;
            $rappelPolicies[] = $policy;

            $apiAt = $policy->apiAt($this->date);
            $teamMonth->addReversalPolicy([
                'policy' => $policy,
                'total_api' => $policy->totalApiAt($this->date),
                'total_commission' => $net,
                'charged_base_ammount' => 0,
                'base_api' => $apiAt['base_api'],
                'base_rate' => 0,
                'base_commission' => 0,
                'charged_complementary_ammount' => 0,
                'complementary_api' => $apiAt['complementary_api'],
                'complementary_rate' => 0,
                'complementary_commission' => 0,
                'months_paid' => 0,
                'payment_splitting' => 'Reativação — devolução revertida',
            ]);

            Log::info("Team reversal for reactivated policy {$policy->number}: +€{$net}");
        }

        // Rappel reversal: mirror of the team clawback, recomputed on current
        // data (v1 approximation), only for policies with a net devolution owed.
        $bonusReversal = BaseCommissionCalculator::rappelRefundForCancelledPolicies(
            $this->teamDirector, $rappelPolicies, 'TeamDirector'
        );

        $teamMonth->commission_reversal = round($totalReversal, 2);
        $teamMonth->bonus_reversal = round($bonusReversal, 2);

        if ($bonusReversal > 0) {
            Log::info("Total rapel reversal for reactivated team policies: €{$bonusReversal}");
        }
    }

    public function calculateRoyal(float $totalDeedAmount): float
    {
        if ($totalDeedAmount == 0) {
            return 0;
        }

        $royalConfig = CommissionSetting::getRoyalConfig('TeamDirector');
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
        $royalConfig = CommissionSetting::getRoyalConfig('TeamDirector');

        // Get the "funding-deeded" status ID
        $deededStatus = \App\Models\ProposalStatus::where('slug', 'funding-deeded')->first();

        if (!$deededStatus) {
            Log::warning("Funding deeded status not found");
            return;
        }

        // Attribute fundings to this commission month: the explicit month chosen by
        // the financeira when marking the credit deeded, or (for older fundings) the
        // month the proposal became "funding-deeded".
        $fundings = BaseCommissionCalculator::applyFundingMonthFilter(
            $this->teamFundings(), $deededStatus, (int) $this->date->year, (int) $this->date->month
        )->get();

        if ($fundings->isEmpty()) {
            return;
        }
        $teamFunding = $this->commissionsSummary->getTeamFunding();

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
            $teamFunding->addFunding($fundingSummary);
        }


        $needsRoyalCalculation = $percentageToReceive == $royalConfig['percentage_qualified'];
        $royalToReceive = $needsRoyalCalculation ? $this->calculateRoyal($totalAmountInFundings) : 0.;

        $teamFunding->commission_receivable = $totalCommissionToReceive + $royalToReceive;
        $teamFunding->total_deed_amount = $totalDeedAmount;
        $teamFunding->royal_receivable = $royalToReceive;
    }

    public function calculateTeamCommission()
    {
        foreach ($this->teamDirector->subordinatesAt($this->date)->whereIn('id', $this->teamSubordinateIds) as $consultant) {

            $consultantWalletUnlockVerifier = new ConsultantWalletUnlock($consultant, $this->month, $this->year);
            $consultantWalletUnlockVerifier->verify();
        }

        $walletUnlockVerifier = new TeamDirectorWalletUnlock($this->teamDirector, $this->month, $this->year);
        $unlockResult = $walletUnlockVerifier->verify();


        $teamMonth = $this->commissionsSummary->getTeam();

        $this->calculateTotalToReceiveInMonth();
        $this->calculateTotalCancelledInMonth();
        $this->calculateTeamReversalsInMonth();
        $this->calculateTotalToReceiveFromFundingsInMonth();
        Log::info("Total API Equipa no mês atual: {$teamMonth->active_api}");
        Log::info("Total apólices feitas pela equipa no mês atual: {$teamMonth->nrActivePolicies()}");

        Log::info("Total a receber sobre o API da equipa: {$teamMonth->commission_receivable}");


        Log::info("Total API Cancelado da equipa no mês atual: {$teamMonth->cancelled_api}");
        Log::info("Total apólices canceladas da equipa no mês atual: {$teamMonth->nrCancelledPolicies()}");

        Log::info("Comissao total de API da equipa a devolver: {$teamMonth->commission_refund}");


        $teamWallet = $this->commissionsSummary->getTeamWallet();
        [$totalGlobalWalletPolicies, $totalAPIGlobalWallet] = $this->calculateGlobalWalletAPI();

        $teamWallet->active_api = $totalAPIGlobalWallet;

        Log::info("Total carteira global da equipa em API: {$teamWallet->active_api}");
        Log::info("Total apólices da carteira global da equipa: " . $totalGlobalWalletPolicies);


        $this->calculateCancelledGlobalWalletAPI();
        Log::info("Total carteira global cancelado da equipa em API: {$teamWallet->cancelled_api}");
        Log::info("Total apólices canceladas da equipa da carteira global: " . $teamWallet->nrCancelledPolicies());

        $this->calculateTotalToReceiveFromWallet();

        Log::info("Total comissão a receber da carteira da equipa: {$teamWallet->commission_receivable}");

    }

    public function computeTotalComission()
    {
        $teamMonth = $this->commissionsSummary->getTeam();
        $teamWallet = $this->commissionsSummary->getTeamWallet();

        Log::info("\n-----------------------------------------------------");
        Log::info("---- Comissao Total de DE {$this->teamDirector->id} ----");
        Log::info("-----------------------------------------------------");
        Log::info("Total API Equipa no mes atual: {$teamMonth->active_api}");
        Log::info("Total a receber de equipa no mês atual: {$teamMonth->commission_receivable}");
        Log::info("Total cancelados em API de equipa no mês atual: {$teamMonth->cancelled_api}");
        Log::info("Total a devolver em API de equipa no mês atual: {$teamMonth->commission_refund}");
        Log::info("Total rapel a devolver em API de equipa no mês atual: {$teamMonth->bonus_refund}");
        Log::info("Total da carteira global em API de pessoal {$teamWallet->active_api}");
        Log::info("Total de carteira a receber da equipa no mês atual: {$teamWallet->commission_receivable}");


        $personalMonth = $this->commissionsSummary->getPersonal();
        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        Log::info("Total API pessoal no mes atual: {$personalMonth->active_api}");
        Log::info("Total a receber de pessoal no mês atual: {$personalMonth->commission_receivable}");
        Log::info("Total cancelados em API de pessoal no mês atual: {$personalMonth->cancelled_api}");
        Log::info("Total a devolver em API de pessoal no mês atual: {$personalMonth->commission_refund}");
        Log::info("Total rapel a devolver em API de pessoal no mês atual: {$personalMonth->bonus_refund}");
        Log::info("Total da carteira global em API de pessoal {$personalWallet->active_api}");
        Log::info("Total de carteira a receber da pessoal no mês atual: {$personalWallet->commission_receivable}");

        $personalFunding = $this->commissionsSummary->getPersonalFunding();
        $teamFunding = $this->commissionsSummary->getTeamFunding();


        $totalAPI = round($personalMonth->active_api + $teamMonth->active_api, 2);

        $grossPersonalCommission = round(
            $personalMonth->commission_receivable - $personalMonth->commission_refund - $personalMonth->bonus_refund
            + $personalMonth->commission_reversal + $personalMonth->bonus_reversal
            + $personalWallet->commission_receivable - $personalWallet->commission_refund
            + $personalFunding->commission_receivable,
            2
        );

        $grossTeamCommission = round(
            $teamMonth->commission_receivable - $teamMonth->commission_refund - $teamMonth->bonus_refund
            + $teamMonth->commission_reversal + $teamMonth->bonus_reversal
            + $teamWallet->commission_receivable - $teamWallet->commission_refund
            + $teamFunding->commission_receivable,
            2
        );
        $grossCommission = round($grossPersonalCommission + $grossTeamCommission, 2);


        $this->commissionsSummary->total_api = $totalAPI;
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = round(
            $personalMonth->commission_refund + $teamMonth->commission_refund
            + $personalWallet->commission_refund + $teamWallet->commission_refund,
            2
        );
        $this->commissionsSummary->total_charged = round($personalMonth->active_charged - $personalMonth->cancelled_charged + $teamMonth->active_charged - $teamMonth->cancelled_charged, 2);

        if ($grossCommission >= 0) {
            $retentionFundCommission = BaseCommissionCalculator::computeRetentionFund($grossCommission, $this->teamDirector->id, $this->month, $this->year, $this->date);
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

    public function calculate()
    {
        Log::info("\n--------------------------------------------------");

        $this->calculateTeamCommission();
        $consultantCommission = new ConsultantCommission($this->teamDirector, $this->month, $this->year);

        /// Compute commission as consultant
        $consultantResult = $consultantCommission->calculate();
        $this->commissionsSummary->setPersonal($consultantResult->getPersonal());
        $this->commissionsSummary->setPersonalWallet($consultantResult->getPersonalWallet());
        $this->commissionsSummary->setPersonalFunding($consultantResult->getPersonalFunding());
        return $this->computeTotalComission();
    }
}
