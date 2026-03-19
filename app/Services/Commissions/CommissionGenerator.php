<?php

namespace App\Services\Commissions;

use App\Models\CancellationDebtBalance;
use App\Models\RoleHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class CommissionGenerator
{
    public function generateCommission(User $user, $month, $year)
    {
        $currentDate = Carbon::now();

        // Use historical role at the target date, falling back to current role
        $targetDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $role = RoleHistory::roleAt($user, $targetDate) ?? $user->getRoleNames()->first();
        $commissionClasses = GenericCommissionMethods::getCommissionClasses();

        if (!isset($commissionClasses[$role])) {
            Log::info("Skipping commission generation for user {$user->name} with role: {$role} (no calculator defined)");
            return; // Skip gracefully instead of throwing error
        }

        // Instantiate the correct class dynamically
        $commissionCalculator = new $commissionClasses[$role]($user, $month, $year);

        // Ensure the class implements CommissionInterface
        if (!$commissionCalculator instanceof CommissionInterface) {
            throw new InvalidArgumentException("The class must implement CommissionInterface");
        }

        $monthYearName = Carbon::createFromDate($year, $month, 1)->format('F Y');
        // Format the output
        Log::info("Compute comission for " . $monthYearName);
        // Calculate commission
        $commissionSummary = $commissionCalculator->calculate($user, $currentDate);

        // If net_amount is negative, the difference represents a cancellation debt
        if ($commissionSummary->net_amount < 0) {
            $debtAmount = abs($commissionSummary->net_amount);
            $commissionSummary->cancellation_debt_created = $debtAmount;
            $commissionSummary->net_amount = 0.0; // Never pay negative to the agent
            Log::info("Cancellation debt created for user {$user->name}: {$debtAmount}€ for {$monthYearName}");
        }

        // Deduct existing cancellation debt from positive net commission
        if ($commissionSummary->net_amount > 0) {
            $existingDebt = CancellationDebtBalance::latestBalanceFor($user->id);
            if ($existingDebt > 0) {
                $deduction = min($existingDebt, $commissionSummary->net_amount);
                $commissionSummary->cancellation_debt_deducted = round($deduction, 2);
                $commissionSummary->net_amount = round($commissionSummary->net_amount - $deduction, 2);
                Log::info("Deducted {$deduction}€ from existing cancellation debt for user {$user->name} ({$monthYearName}). Remaining net: {$commissionSummary->net_amount}€");
            }
        }

        CommissionToDBConverter::saveToDatabase($commissionSummary, $user->id);

    }
}
