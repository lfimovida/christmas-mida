<?php

namespace App\Services\WalletUnlock;

use App\Models\CommissionSetting;
use App\Models\Policy;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class TeamDirectorWalletUnlock implements WalletUnlockInterface
{
    protected User $teamDirector;
    protected Carbon $date;

    public function __construct(User $teamDirector, $month, $year)
    {
        $this->teamDirector = $teamDirector;
        $this->date = Carbon::createFromDate($year, $month, 1)->endOfMonth();
    }

    private function teamPolicies()
    {
        return Policy::whereIn('user_id', $this->teamDirector->subordinates()->pluck('id'))
            ->with('insuranceType')
            ->where('start_date', '>=', $this->teamDirector->team_unlock_start_date)
            ->where('start_date', '<=', $this->date);
    }

    public function calculateTotalAPIForWalletUnlock(Carbon $referenceDate)
    {
        $totalAPI = 0;
        foreach ($this->teamPolicies()->get() as $policy) {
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
        $initialUnlockStartDate = $this->teamDirector->team_unlock_start_date;
        Log::info("--- Verifying wallet unlock for teamDirector " . $this->teamDirector->id . " ---");

        if ($this->teamDirector->wallet_force_unlocked) {
            Log::info("Wallet is force-unlocked (manual override) for teamDirector: " . $this->teamDirector->id);
            return [
                'initialUnlockStatus'   => true,
                'initialUnlockStartDate' => $initialUnlockStartDate
            ];
        }

        if ($this->teamDirector->team_wallet_unlocked) {
            Log::info("Wallet is unlocked for teamDirector : " . $this->teamDirector->id);
            return [
                'initialUnlockStatus'   => true,
                'initialUnlockStartDate' => $initialUnlockStartDate
            ];
        }

        $apiForWalletUnlock = CommissionSetting::getWalletUnlockThreshold('TeamDirector', $this->date, $this->teamDirector);

        if (!GenericWalletUnlockMethods::hasOneYearPassedSinceUnlockStart($this->date, Carbon::parse($this->teamDirector->team_unlock_start_date))) {
            Log::info("A year has not passed since: " . $this->teamDirector->team_unlock_start_date);
        } else {
            while (GenericWalletUnlockMethods::hasOneYearPassedSinceUnlockStart($this->date, Carbon::parse($this->teamDirector->team_unlock_start_date))) {

                $unlockStartDate = Carbon::parse($this->teamDirector->team_unlock_start_date);

                $referenceDate = $unlockStartDate->copy()->addMonths(11);
                Log::info("Computing for date: " . $referenceDate);

                $totalAPIForUnlock = $this->calculateTotalAPIForWalletUnlock($referenceDate);


                if ($totalAPIForUnlock < $apiForWalletUnlock) {
                    Log::info("Team director did not meet the wallet unlock requirements: " . $totalAPIForUnlock);
                    Log::info("Old unlock start date: " . $this->teamDirector->team_unlock_start_date);

                    $this->teamDirector->team_unlock_start_date =
                        $newUnlockData = $unlockStartDate->copy()->addYear();
                    $this->teamDirector->team_unlock_start_date = $newUnlockData;

                    Log::info("New unlock start date: " . $this->teamDirector->team_unlock_start_date);
                } else {
                    Log::info("Team director unlocked the wallet with API " . $totalAPIForUnlock);
                    $this->teamDirector->team_wallet_unlocked = true;
                    $this->teamDirector->save();
                    return [
                        'initialUnlockStatus'   => true,
                        'initialUnlockStartDate' => $initialUnlockStartDate
                    ];
                }
            }
        }

        $this->teamDirector->save();
        return [
            'initialUnlockStatus'   => false,
            'initialUnlockStartDate' => $initialUnlockStartDate
        ];
    }
}
