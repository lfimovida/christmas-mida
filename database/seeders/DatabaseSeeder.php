<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;

use App\Models\HealthHospitalizationPlan;
use App\Models\HomeLifeInsuranceType;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            UsersSeeder::class,
            PolicyholderRelationshipSeeder::class,
            RolesSeeder::class,
            CommissionTypeSeeder::class,
            BusinessSectorSeeder::class,
            InsuranceTypeSeeder::class,
            PaymentOptionsSeeder::class,
            PaymentSplittingSeeder::class,
            ProposalStatusSeeder::class,
            PolicyStatusSeeder::class,
            GenderSeeder::class,
            FullLifeInsuranceCoverageSeeder::class,
            HealthHospitalizationInsuranceCoverageSeeder::class,
            HomeLifeInsuranceType::class,
            HomeLifeInsuranceCoverageSeeder::class,
            InsuranceRiskSeeder::class,
            PersonalAccidentsInsuranceCoverageSeeder::class,
            RolesSeeder::class,
            InsurancePlanSeeder::class,
            MonthSeeder::class
        ]);
    }
}
