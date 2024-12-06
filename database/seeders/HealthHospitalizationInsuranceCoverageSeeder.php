<?php

namespace Database\Seeders;

use App\Models\InsuranceCoverage;
use App\Models\InsurancePlan;
use App\Models\InsuranceType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class HealthHospitalizationInsuranceCoverageSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $health_and_hospitalization = collect([
            'Seguro de Saúde e Hospitalização' => [
                'Simples' => [
                    'Produto Base',
                    'Ambulatório Capital 1000 Euros',
                    'Ambulatório Consultas 8 Consultas, 2 Exames E 2 Análise por Ano',
                    'Morte Por Acidente 25 000 Euros',
                    'Ambulatório Acidente 2 500 Euros',
                    'Acesso À Rede Dentinet Sem Limite',
                    'Capital De Estomatologia 250 Euros',
                    'Capital De Estomatologia 500 Euros',
                ],
                'Completo' => [
                    'Produto Base',
                    'Ambulatório Capital 1000 Euros',
                    'Ambulatório Capital 2000 Euros',
                    'Ambulatório Consultas 8 Consultas, 2 Exames E 2 Análise Por Ano',
                    'Morte Por Acidente 25 000 Euros',
                    'Ambulatório Acidente 2 500 Euros',
                    'Reforço De Capital De Dg 1000 Euros',
                    'Reforço De Capital De Dg 25 000 Euros',
                    'Segunda Opinião Médica Sem Limite',
                    'Acesso À Rede Dentinet Sem Limite',
                    'Capital De Estomatologia 250 Euros',
                    'Capital De Estomatologia 500 Euros',
                ],
                'Total' => [
                    'Produto Base',
                    'Capital De Estomatologia 250 Euros',
                    'Capital De Estomatologia 500 Euros',
                ],
                'Plano de Saúde Único' => ["Plano Saúde Único"]
            ]
        ]);

        foreach ($health_and_hospitalization as $type => $coverages_plans) {
            $insurance = InsuranceType::where('name', $type)->first();

            if ($insurance) {
                $insurance_id = $insurance->id;

                foreach ($coverages_plans as $plan => $coverages) {
                    $plan = InsurancePlan::where('name', $plan)->first();

                    if ($plan) {
                        $plan_id = $plan->id;

                        foreach ($coverages as $coverage) {
                            InsuranceCoverage::firstOrCreate([
                                'name' => $coverage,
                                'insurance_type_id' => $insurance_id,
                                'insurance_plan_id' => $plan_id,
                                'mandatory' => Str::contains($coverage, "Produto Base") or Str::contains($coverage, "Plano Saúde Único")
                            ]);
                        }
                    }
                }
            }
        }
    }
}
