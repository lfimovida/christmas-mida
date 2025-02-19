<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;

class UserPolicyService
{
    public function getTotalAPI(User $user): float
    {
        return $user->visiblePolicies()
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function getTotalAPIInDate(User $user, Carbon $date): float
    {
        return $user->visiblePolicies()
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }
}
}
