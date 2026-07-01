<?php


namespace App\Services\Commissions;

use Carbon\Carbon;

class GenericCommissionMethods
{

    public static function getCommissionClasses()
    {
        return [
            'Consultant'             => ConsultantCommission::class,
            'TeamDirector'           => TeamDirectorCommission::class,
            'JuniorDistrictDirector' => JuniorDistrictDirectorCommission::class,
            'Coordinator' => CoordinatorCommission::class,
            'NationalCoordinator' => NationalCoordinatorCommission::class,
            'OperationsDirector' => OperationsDirectorCommission::class,
            'CreditTeamManager' => CreditTeamManagerCommission::class,
        ];
    }

    public static function getDateForLastDayOfMonth($month, $year): Carbon
    {
        return Carbon::createFromDate($year, $month, 1)->endOfMonth();
    }
}
