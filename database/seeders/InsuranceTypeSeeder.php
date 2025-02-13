<?php

namespace Database\Seeders;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use Illuminate\Database\Seeder;

class InsuranceTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $insurance_type_list = collect([
            ['name' => 'Seguro de Saúde e Hospitalização', 'slug' => 'health-hospitalization', 'rv_code' => '91'],
            ['name' => 'Seguro de Vida Habitação', 'slug' => 'home-life', 'rv_code' => '07'],
            ['name' => 'Seguro de Acidentes Pessoais Global', 'slug' => 'personal-accidents', 'rv_code' => '93'],
            ['name' => 'Seguro de Vida Pleno', 'slug' => 'full-life', 'rv_code' => '08']
        ]);

        foreach ($insurance_type_list as $insurance) {
            $business_sector = BusinessSector::where('slug', 'insurances')->first();
            InsuranceType::firstOrCreate(['name' => $insurance['name'], 'slug' => $insurance['slug'], 'business_sector_id' => $business_sector->id, 'rv_code' => $insurance['rv_code']]);
        }
    }
}
