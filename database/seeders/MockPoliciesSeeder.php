<?php

namespace Database\Seeders;

use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class MockPoliciesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $mockPolicies = [
            #Consultor test
            ['number' => '0001', 'start_date' => Carbon::parse("2023-01-02"), 'base_api' => 300, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor.com', 'insurance_type_id' => 2],
            ['number' => '0002', 'start_date' => Carbon::parse("2023-06-02"), 'base_api' => 1000, 'complementary_api' => 1000, 'payment_splitting_id' => 1, 'policy_status_id' => 2, 'user_id_email' => 'lf@consultor.com', 'insurance_type_id' => 2, 'cancel_date' => Carbon::parse("2024-01-01")],
            ['number' => '0003', 'start_date' => Carbon::parse("2024-01-05"), 'base_api' => 1000, 'complementary_api' => 1000, 'payment_splitting_id' => 4, 'policy_status_id' => 2, 'user_id_email' => 'lf@consultor.com', 'insurance_type_id' => 2, 'cancel_date' => Carbon::parse("2024-06-30")],
            ['number' => '0004', 'start_date' => Carbon::parse("2024-01-31"), 'base_api' => 1000, 'complementary_api' => 1000, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor.com', 'insurance_type_id' => 2],


            # DE/DDJ/CN/DO Tests
            ['number' => '1101', 'start_date' => Carbon::parse("2023-01-02"), 'base_api' => 500, 'complementary_api' => 500, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor1.com', 'insurance_type_id' => 2],
            ['number' => '1102', 'start_date' => Carbon::parse("2023-01-03"), 'base_api' => 1000, 'complementary_api' => 1000, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor1.com', 'insurance_type_id' => 2],

            ['number' => '1103', 'start_date' => Carbon::parse("2023-02-02"), 'base_api' => 1500, 'complementary_api' => 1500, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor2.com', 'insurance_type_id' => 2],

            ['number' => '1104', 'start_date' => Carbon::parse("2023-02-02"), 'base_api' => 5000, 'complementary_api' => 5000, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor3.com', 'insurance_type_id' => 2],

            ['number' => '1105', 'start_date' => Carbon::parse("2023-04-03"), 'base_api' => 12500, 'complementary_api' => 12500, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor4.com', 'insurance_type_id' => 2],
            ['number' => '1106', 'start_date' => Carbon::parse("2023-04-03"), 'base_api' => 12500, 'complementary_api' => 12500, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor4.com', 'insurance_type_id' => 2],

            ['number' => '1107', 'start_date' => Carbon::parse("2024-04-03"), 'base_api' => 12000, 'complementary_api' => 0, 'payment_splitting_id' => 4, 'policy_status_id' => 1, 'user_id_email' => 'lf@consultor5.com', 'insurance_type_id' => 2],

            ['number' => '1108', 'start_date' => Carbon::parse("2024-01-09"), 'base_api' => 2000, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 2, 'user_id_email' => 'lf@consultor6.com', 'insurance_type_id' => 2, 'cancel_date' => Carbon::parse("2024-04-03")],

            ['number' => '1109', 'start_date' => Carbon::parse("2024-04-03"), 'base_api' => 1000, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 1, 'user_id_email' => 'lf@de1.com', 'insurance_type_id' => 2],

            ['number' => '1110', 'start_date' => Carbon::parse("2024-01-01"), 'base_api' => 1000, 'complementary_api' => 0, 'payment_splitting_id' => 1, 'policy_status_id' => 2, 'user_id_email' => 'lf@de1.com', 'insurance_type_id' => 2, 'cancel_date' => Carbon::parse("2024-04-03")],
        ];

        foreach ($mockPolicies as $policy) {
            Policy::firstOrCreate([
                'number' => InsuranceType::where('id', $policy['insurance_type_id'])->first()->rv_code . "/" . $policy['number'],
                'start_date' => $policy['start_date'],
                'base_api' => $policy['base_api'],
                'taxpayer_number' => rand(100000000, 999999999),
                'complementary_api' => $policy['complementary_api'],
                'payment_splitting_id' => $policy['payment_splitting_id'],
                'policy_status_id' => $policy['policy_status_id'],
                'user_id' =>  isset($policy['user_id_email']) ? User::where('email', $policy['user_id_email'])->first()->id : null,
                'insurance_type_id' => $policy['insurance_type_id'],
                'cancel_date' => $policy['cancel_date'] ?? null,
            ]);
        }
    }
}
