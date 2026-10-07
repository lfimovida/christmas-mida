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
    /**
     * Quem regenerar numa geração a partir de ficheiros RVS: os utilizadores
     * tocados pelos ficheiros, os seus supervisores (até 5 níveis) e SEMPRE
     * os Coordenadores Nacionais (LF-1470: a base deles é a produção da
     * empresa inteira, por isso qualquer apólice mexida muda o seu extrato).
     * Só ficam os que têm um dos papéis com comissão. Partilhado pela página
     * (CommissionController::generateCommissionsPost) e pelo comando
     * commission:generate-from-files.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function usersAffectedByFiles(array $seedUserIds, array $commissionRoles)
    {
        $affectedUserIds = array_values(array_unique($seedUserIds));
        $currentIds = $affectedUserIds;
        for ($depth = 0; $depth < 5; $depth++) {
            $supervisorIds = User::whereIn('id', $currentIds)
                ->whereNotNull('supervisor_id')
                ->pluck('supervisor_id')
                ->toArray();
            $newIds = array_values(array_diff($supervisorIds, $affectedUserIds));
            if (empty($newIds)) break;
            $affectedUserIds = array_merge($affectedUserIds, $newIds);
            $currentIds = $newIds;
        }

        $affectedUserIds = array_values(array_unique(array_merge(
            $affectedUserIds,
            User::whereHas('roles', fn ($q) => $q->where('name', 'NationalCoordinator'))->pluck('id')->all()
        )));

        return User::whereIn('id', $affectedUserIds)
            ->whereHas('roles', function ($query) use ($commissionRoles) {
                $query->whereIn('name', $commissionRoles);
            })->get();
    }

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
