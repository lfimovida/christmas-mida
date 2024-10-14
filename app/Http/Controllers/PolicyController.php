<?php

namespace App\Http\Controllers;

use App\Enums\PolicyStatusEnum;
use App\Models\Month;
use App\Models\Policy;
use App\Models\PolicyStatus;
use Inertia\Inertia;
use Carbon\Carbon;

class PolicyController extends Controller
{
    private function generateRandomDate()
    {
        // Get the current year
        $currentYear = Carbon::now()->year;

        // Generate a random date within the same year
        $randomDate = Carbon::createFromDate($currentYear, rand(1, 12), rand(1, 28))
            ->setTime(rand(0, 23), rand(0, 59), rand(0, 59));

        return $randomDate;
    }
    private function generateRandomData()
    {

        $policies = collect([]);

        for ($i = 1; $i <= 20; $i++) {
            $policy = new Policy();
            $policy->id = $i;
            $policy->policy_number = random_int(0, 1000);
            $policy->register_date = $this->generateRandomDate();


            if ($i <= 5) {
                $policy->policy_status_id = PolicyStatusEnum::APPROVED;
            } else if ($i <= 10) {
                $policy->policy_status_id = PolicyStatusEnum::REFUSED;
            } else if ($i <= 13) {
                $policy->policy_status_id = PolicyStatusEnum::PENDING_ACCEPTANCE;
            } else if ($i <= 14) {
                $policy->policy_status_id = PolicyStatusEnum::PENDING_ELEMENTS;
            } else if ($i <= 15) {
                $policy->policy_status_id = PolicyStatusEnum::PENDING_MEDICAL;
            } else if ($i <= 20) {
                $policy->policy_status_id = PolicyStatusEnum::CANCELED;
            }
            $policies->push($policy);
        }

        return $policies;
    }

    public function __invoke()
    {
        $policies = $this->generateRandomData();
        $current_month = ucfirst(Carbon::now()->locale('pt_PT')->translatedFormat('F'));
        return Inertia::render('Policy/PoliciesDisplay', ['policies' => $policies, "all_statuses" => PolicyStatus::all(), 'months' => Month::all(), 'current_month' => $current_month]);
    }
}
