<?php
namespace App\Services\Commissions;

class OperationsDirectorCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'OperationsDirector';
    }
}
