<?php

namespace App\Services\Commissions;

use App\Models\Policy;
use App\Models\User;
use App\Services\WalletUnlock\ConsultantWalletUnlock;
use App\Services\WalletUnlock\TeamDirectorWalletUnlock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class JuniorDistrictDirectorCommission implements CommissionInterface
{
    protected User $juniorDistrictDirector;
    protected Carbon $date;

    public function __construct(User $juniorDistrictDirector, Carbon $date = null)
    {
        $this->juniorDistrictDirector = $juniorDistrictDirector;
        $this->date = $date ?? Carbon::now();
    }

    private function getCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.global_commissions.JuniorDistrictDirector");

        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
        ];
    }

    public function calculate()
    {
        $subordinates = collect([]);

        Log::info("\n--------------------------------------------------");
        foreach ($this->juniorDistrictDirector->subordinates()->get() as $subordinate) {

            $role = $subordinate->getRoleNames()->first();
            $commissionClasses = GenericCommissionMethods::getCommissionClasses();

            // Instantiate the correct class dynamically
            $commissionCalculator = new $commissionClasses[$role]($subordinate, $this->date);
            $result = $commissionCalculator->calculate();
            dd($result);
        }
    }
}
