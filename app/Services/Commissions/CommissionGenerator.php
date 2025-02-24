<?php

namespace App\Services\Commissions;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class CommissionGenerator
{
    public function generateCommission(User $user, Carbon $date = null)
    {
        $currentDate = $date ?? Carbon::now();

        $role = $user->getRoleNames()->first();
        $commissionClasses = GenericCommissionMethods::getCommissionClasses();

        if (!isset($commissionClasses[$role])) {
            throw new InvalidArgumentException("No commission calculator found for role: " . $role);
        }

        // Instantiate the correct class dynamically
        $commissionCalculator = new $commissionClasses[$role]($user, $date);

        // Ensure the class implements CommissionInterface
        if (!$commissionCalculator instanceof CommissionInterface) {
            throw new InvalidArgumentException("The class must implement CommissionInterface");
        }

        $nextMonth = $currentDate->copy()->addMonthNoOverflow();
        // Format the output
        $formattedNextMonth = $nextMonth->format('F Y');
        Log::info("Compute comission for " . $formattedNextMonth);
        // Calculate commission
        return $commissionCalculator->calculate($user, $currentDate);
    }
}
