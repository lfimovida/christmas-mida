<?php

namespace Database\Seeders;

use App\Models\HomeLifeInsuranceType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class HomeLifeInsuranceTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        HomeLifeInsuranceType::firstOrCreate(['name' => 'Transferência']);
        HomeLifeInsuranceType::firstOrCreate(['name' => 'Novo']);
    }
}
