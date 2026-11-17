<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;

use App\Models\FamilyRelationship;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RolesSeeder::class,
            CommissionTypeSeeder::class,
            UsersSeeder::class,
            BusinessSectorSeeder::class,
            InsuranceTypeSeeder::class,
            PaymentOptionsSeeder::class,
            PaymentSplittingSeeder::class,
            ProposalStatusSeeder::class,
            PolicyStatusSeeder::class,
            GenderSeeder::class,
            HomeLifeInsuranceTypeSeeder::class,
            InsuranceRiskSeeder::class,
            RolesSeeder::class,
            // LF-100495 — capacidades e atributos do papel (depois dos papéis).
            CapabilitiesSeeder::class,
            MonthSeeder::class,
            InsurancePlanSeeder::class,
            HealthHospitalizationInsuranceCoverageSeeder::class,
            HomeLifeInsuranceCoverageSeeder::class,
            PersonalAccidentsInsuranceCoverageSeeder::class,
            FullLifeInsuranceCoverageSeeder::class,
            FamilyRelationshipSeeder::class,
            APITokenSeeder::class,
            CommissionStatusSeeder::class,
            BankSeeder::class,
            EmailNotificationTypesSeeder::class,
            FundingRequiredDocumentsSeeder::class,
            PropertyRequiredDocumentsSeeder::class,
            NewsCategoriesSeeder::class,
            ManualArticlesSeeder::class,
            ManualArticlesContentSeeder::class,
            AcompanhamentoQuestionSetSeeder::class,
        ]);
    }
}
