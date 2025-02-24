<?php


namespace App\Services\WalletUnlock;

use Carbon\Carbon;

class GenericWalletUnlockMethods
{
    public static function hasOneYearPassedSinceUnlockStart(Carbon $currentDate, Carbon $unlockStartDate)
    {

        return ($currentDate->year - $unlockStartDate->year) * 12
            + ($currentDate->month - $unlockStartDate->month) + 1 >= 12;
    }

    public static function policyQualifiesForUnlock(Carbon $currentDate, Carbon $policyStartDate)
    {
        $diff = ($currentDate->year - $policyStartDate->year) * 12 +
                ($currentDate->month - $policyStartDate->month);

        return $diff <= 12 && $diff >= 0;
    }

    public static function isAfterReferenceDate(Carbon $referenceDate, Carbon $policyEndDate)
    {
        return $policyEndDate->year > $referenceDate->year ||
               ($policyEndDate->year == $referenceDate->year && $policyEndDate->month > $referenceDate->month);
    }
}
