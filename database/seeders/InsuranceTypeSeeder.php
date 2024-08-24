<?php

namespace Database\Seeders;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class InsuranceTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $insurance_type_list = collect(['Plano De Saude', 'Seguro De Saúde', 'Vida Pleno', 'Acidente Pessoal', 'Vida Habitação']);

        foreach ($insurance_type_list as $insurance) {
            $business_sector = BusinessSector::where('name', 'Seguros')->first();
            InsuranceType::firstOrCreate(['name' => $insurance, 'business_sector_id' => $business_sector->id]);
        }
    }
}
