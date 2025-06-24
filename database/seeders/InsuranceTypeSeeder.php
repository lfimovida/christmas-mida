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
            ['name' => 'Seguro de Saúde e Hospitalização', 'slug' => 'health-hospitalization', 'rv_code' => '91', 'acronym' => 'SH'],
            ['name' => 'Seguro de Vida Habitação', 'slug' => 'home-life', 'rv_code' => '07', 'acronym' => 'VH'],
            ['name' => 'Seguro de Acidentes Pessoais Global', 'slug' => 'personal-accidents', 'rv_code' => '93',  'acronym' => 'APS'],
            ['name' => 'Seguro de Vida Pleno', 'slug' => 'full-life', 'rv_code' => '08', 'acronym' => 'VP']
        ]);

        foreach ($insurance_type_list as $insurance) {
            $business_sector = BusinessSector::where('slug', 'insurances')->first();

            InsuranceType::updateOrCreate(
                [
                    'name' => $insurance['name'],
                ],
                [
                    'slug' => $insurance['slug'],
                    'business_sector_id' => $business_sector->id,
                    'rv_code' => $insurance['rv_code'],
                    'acronym' => $insurance['acronym'],
                ]
            );
        }
    }
}
