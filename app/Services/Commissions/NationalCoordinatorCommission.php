<?php

namespace App\Services\Commissions;

class NationalCoordinatorCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'NationalCoordinator';
    }
}
