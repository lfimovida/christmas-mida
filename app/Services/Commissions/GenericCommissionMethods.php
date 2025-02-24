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
        ];
    }

    public static function getSplittingFactorForMonthsToPayFromPolicy($policy)
    {
        $factors_list = config('commissions.splitting_factor_for_months_to_pay');
        if (!$policy->paymentSplitting) {
            return 1;
        }
        return $factors_list[$policy->paymentSplitting->name] ?? 1;
    }

    public static function getSplittingFactorForCommissionFromPolicy($policy)
    {
        $factors_list = config('commissions.splitting_factor_for_comission');
        if (!$policy->paymentSplitting) {
            return 1;
        }
        return $factors_list[$policy->paymentSplitting->name] ?? 1;
    }
}
