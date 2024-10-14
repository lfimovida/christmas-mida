<?php

namespace Database\Seeders;

use App\Models\CoveragesPlan;
use App\Models\InsuranceType;
use Illuminate\Database\Seeder;

class CoveragesPlansSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {

        $list = collect(
            [
                ["plans" => ['Simples', 'Completo', 'Total', 'Plano de Saúde Único'], 'insurance' => 'Seguro de Saúde e Hospitalização']
            ]
        );


        foreach ($list as $item) {
            $plans = $item['plans'];
            $insurance = $item['insurance'];
            $insurance_id = InsuranceType::where('name', $insurance)->first()->id;

            foreach ($plans as $plan)
                CoveragesPlan::firstOrCreate(['name' => $plan, 'insurance_type_id' => $insurance_id]);
        }
    }
}
