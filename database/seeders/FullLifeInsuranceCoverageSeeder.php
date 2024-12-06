<?php

namespace Database\Seeders;

use App\Models\InsuranceCoverage;
use App\Models\InsuranceType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;


class FullLifeInsuranceCoverageSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options = collect([
            'Seguro de Vida Pleno' =>
            [
                'Produto Base (Morte, Invalidez Absoluta E Definitiva)',
                'Invalidez Total E Permanente 60%',
                'Morte Por Acidente',
                'Morte Por Acidente Por Circulação',
                'Subsídio diário De hospitalização',
                'Doenças graves',
                'Filhos Menores A Cargos',
                'Lista De Espera',
                'Subsídio De Funeral',
            ],
        ]);

        foreach ($options as $type => $coverages) {
            $insurance = InsuranceType::where('name', $type)->first();

            if ($insurance) {
                $insurance_id = $insurance->id;

                foreach ($coverages as $coverage) {
                    InsuranceCoverage::firstOrCreate([
                        'name' => $coverage,
                        'insurance_type_id' => $insurance_id,
                        'mandatory' => Str::contains($coverage, "Produto Base")
                    ]);
                }
            }
        }
    }
}
