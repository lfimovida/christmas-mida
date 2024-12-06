<?php

namespace Database\Seeders;

use App\Models\InsurancePlan;
use App\Models\InsuranceType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class InsurancePlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options_list = collect([
            'Seguro de Saúde e Hospitalização' => ['Simples', 'Completo', 'Total', 'Plano de Saúde Único'],
            'Seguro de Acidentes Pessoais Global' => [
                'Opção S',
                'Opção M',
                'Opção L',
                'Opção XL'
            ]
        ]);
        foreach ($options_list as $key => $values) {
            $insurance = InsuranceType::where('name', $key)->first();
            if ($insurance) {
                $insurance_id = $insurance->id;

                foreach ($values as $value) {
                    InsurancePlan::firstOrCreate([
                        'name' => $value,
                        'insurance_type_id' => $insurance_id,
                    ]);
                }
            }
        }
    }
}
