<?php

namespace Database\Seeders;

use App\Models\Policy;
use Carbon\Carbon;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class MockPoliciesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $mockPolicies = [
            ['number' => '1101', 'start_date' => Carbon::parse("2023-01-02 00:00:00"), 'base_api' => 500, 'complementary_api' => 500, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id' => 12, 'insurance_type_id' => 2],
            ['number' => '1102', 'start_date' => Carbon::parse("2023-01-03 00:00:00"), 'base_api' => 1000, 'complementary_api' => 1000, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id' => 12, 'insurance_type_id' => 2],

            ['number' => '1103', 'start_date' => Carbon::parse("2023-02-02 00:00:00"), 'base_api' => 1500, 'complementary_api' => 1500, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id' => 13, 'insurance_type_id' => 2],

            ['number' => '1104', 'start_date' => Carbon::parse("2023-02-02 00:00:00"), 'base_api' => 5000, 'complementary_api' => 5000, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id' => 14, 'insurance_type_id' => 2],

            ['number' => '1105', 'start_date' => Carbon::parse("2023-04-03 00:00:00"), 'base_api' => 12500, 'complementary_api' => 12500, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id' => 15, 'insurance_type_id' => 2],
            ['number' => '1106', 'start_date' => Carbon::parse("2023-04-03 00:00:00"), 'base_api' => 12500, 'complementary_api' => 12500, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id' => 15, 'insurance_type_id' => 2],

            ['number' => '1107', 'start_date' => Carbon::parse("2024-04-03 00:00:00"), 'base_api' => 12000, 'complementary_api' => 0, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id' => 16, 'insurance_type_id' => 2],

            ['number' => '1108', 'start_date' => Carbon::parse("2024-01-09 00:00:00"), 'base_api' => 2000, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 2, 'user_id' => 17, 'insurance_type_id' => 2, 'cancel_date' => Carbon::parse("2024-04-03 00:00:00")],

            ['number' => '1109', 'start_date' => Carbon::parse("2024-04-03 00:00:00"), 'base_api' => 1000, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id' => 18, 'insurance_type_id' => 2],

            ['number' => '1110', 'start_date' => Carbon::parse("2024-01-01 00:00:00"), 'base_api' => 1000, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 2, 'user_id' => 18, 'insurance_type_id' => 2, 'cancel_date' => Carbon::parse("2024-04-03 00:00:00")],
        ];

        foreach ($mockPolicies as $policy) {
            Policy::firstOrCreate($policy);
        }
    }
}
