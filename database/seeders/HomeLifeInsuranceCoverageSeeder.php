<?php

namespace Database\Seeders;

use App\Models\InsuranceCoverage;
use App\Models\InsurancePlan;
use App\Models\InsuranceType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class HomeLifeInsuranceCoverageSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options = collect([
            'Seguro de Vida Habitação' =>
            [
                'Invalidez Absoluta E Definitiva (Seguro Base)',
                'Invalidez Total E Permanente 60% (Seguro Completo)'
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
                        'mandatory' => Str::contains($coverage, "Seguro Base")
                    ]);
                }
            }
        }
    }
}
