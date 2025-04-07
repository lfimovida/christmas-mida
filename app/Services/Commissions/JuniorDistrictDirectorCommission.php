<?php

namespace App\Services\Commissions;

class JuniorDistrictDirectorCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'JuniorDistrictDirector';
    }
}
