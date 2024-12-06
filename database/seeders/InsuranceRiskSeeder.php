<?php

namespace Database\Seeders;

use App\Models\InsuranceRisk;
use App\Models\InsuranceType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class InsuranceRiskSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options = collect([
            'Seguro de Acidentes Pessoais Global' =>
            [
                'Risco profissional e extra-profissional',
                'Risco extra-profissional',
            ]
        ]);

        foreach ($options as $type => $coverages) {
            $insurance = InsuranceType::where('name', $type)->first();

            if ($insurance) {
                $insurance_id = $insurance->id;

                foreach ($coverages as $coverage) {
                    InsuranceRisk::firstOrCreate([
                        'name' => $coverage,
                        'insurance_type_id' => $insurance_id,
                    ]);
                }
            }
        }
    }
}
