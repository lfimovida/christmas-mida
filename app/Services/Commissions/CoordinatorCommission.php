<?php

namespace App\Services\Commissions;

class CoordinatorCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'Coordinator';
    }
}
