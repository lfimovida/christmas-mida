<?php

namespace App\Services\WalletUnlock;

use App\Models\CommissionSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ConsultantWalletUnlock implements WalletUnlockInterface
{
    protected User $consultant;
    protected Carbon $date;

    public function __construct(User $consultant, $month, $year)
    {
        $this->consultant = $consultant;
        $this->date = Carbon::createFromDate($year, $month, 1)->endOfMonth();
    }

    public function calculateTotalAPIForWalletUnlock(Carbon $referenceDate)
    {
        $totalAPI = 0;
        foreach ($this->consultant->visiblePolicies()->get() as $policy) {
            if (
                ($policy->cancel_date === null || GenericWalletUnlockMethods::isAfterReferenceDate($referenceDate, Carbon::parse($policy->cancel_date))) &&
                GenericWalletUnlockMethods::policyQualifiesForUnlock($referenceDate, Carbon::parse($policy->start_date))
            ) {
                $totalAPI += $policy->base_api + $policy->complementary_api;
            }
        }

        return $totalAPI;
    }

    public function verify()
    {
        $initialUnlockStartDate = $this->consultant->unlock_start_date;

        Log::info("--- Verifying wallet unlock for consultant " . $this->consultant->id . " ---");

        if ($this->consultant->wallet_force_unlocked) {
            Log::info("Wallet is force-unlocked (manual override) for consultant: " . $this->consultant->id);
            return [
                'initialUnlockStatus'   => true,
                'initialUnlockStartDate' => $initialUnlockStartDate
            ];
        }

        if ($this->consultant->wallet_unlocked) {
            Log::info("Wallet is unlocked for consultant : " . $this->consultant->id);
            return [
                'initialUnlockStatus'   => true,
                'initialUnlockStartDate' => $initialUnlockStartDate
            ];
        }

        $apiForWalletUnlock = CommissionSetting::getWalletUnlockThreshold('Consultant', $this->date, $this->consultant);

        if (!GenericWalletUnlockMethods::hasOneYearPassedSinceUnlockStart($this->date, Carbon::parse($this->consultant->unlock_start_date))) {
            Log::info("A year has not passed since: " . $this->consultant->unlock_start_date);
        } else {
            while (GenericWalletUnlockMethods::hasOneYearPassedSinceUnlockStart($this->date, Carbon::parse($this->consultant->unlock_start_date))) {

                $unlockStartDate = Carbon::parse($this->consultant->unlock_start_date);

                $referenceDate = $unlockStartDate->copy()->addMonths(11);
                Log::info("Computing for date: " . $referenceDate);

                $totalAPIForUnlock = $this->calculateTotalAPIForWalletUnlock($referenceDate);


                if ($totalAPIForUnlock < $apiForWalletUnlock) {
                    Log::info("Agent did not meet the wallet unlock requirements: " . $totalAPIForUnlock);
                    Log::info("Old unlock start date: " . $this->consultant->unlock_start_date);

                    $this->consultant->unlock_start_date =
                        $newUnlockData = $unlockStartDate->copy()->addYear();
                    $this->consultant->unlock_start_date = $newUnlockData;

                    Log::info("New unlock start date: " . $this->consultant->unlock_start_date);
                } else {
                    Log::info("Agent unlocked the wallet");
                    $this->consultant->wallet_unlocked = true;
                    $this->consultant->save();
                    return [
                        'initialUnlockStatus'   => true,
                        'initialUnlockStartDate' => $initialUnlockStartDate
                    ];
                }
            }
        }

        $this->consultant->save();
        return [
            'initialUnlockStatus'   => false,
            'initialUnlockStartDate' => $initialUnlockStartDate
        ];
    }
}
