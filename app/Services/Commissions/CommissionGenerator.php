<?php

namespace App\Services\Commissions;

use App\Models\User;
use Carbon\Carbon;
use InvalidArgumentException;

class CommissionGenerator
{
    protected array $commissionClasses = [
        'Consultant' => ConsultantCommission::class,
        'TeamDirector' => TeamDirectorCommission::class,
    ];

    public function generateCommission(User $user, Carbon $date = null)
    {
        $currentDate = $date ?? Carbon::now();

        $role = $user->getRoleNames()->first();

        if (!isset($this->commissionClasses[$role])) {
            throw new InvalidArgumentException("No commission calculator found for role: " . $role);
        }

        // Instantiate the correct class dynamically
        $commissionCalculator = new $this->commissionClasses[$role]($user, $date);

        // Ensure the class implements CommissionInterface
        if (!$commissionCalculator instanceof CommissionInterface) {
            throw new InvalidArgumentException("The class must implement CommissionInterface");
        }

        // Calculate commission
        return $commissionCalculator->calculate($user, $currentDate);
    }
}
