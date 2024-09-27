<?php

namespace Database\Seeders;

use App\Models\BusinessSector;
use App\Models\ConsultantType;
use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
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
            ConsultantTypeSeeder::class,
            BusinessSectorSeeder::class,
            InsuranceTypeSeeder::class,
            PaymentOptionsSeeder::class,
            PaymentSplittingSeeder::class,
            ProposalStatusesSeeder::class,
            PolicyStatusesSeeder::class,
            GenderSeeder::class,
        ]);
    }
}
