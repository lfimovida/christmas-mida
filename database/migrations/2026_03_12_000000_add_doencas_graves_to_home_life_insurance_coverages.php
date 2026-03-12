<?php

use App\Models\InsuranceCoverage;
use App\Models\InsuranceType;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $insurance = InsuranceType::where('slug', 'home-life')->first();

        if ($insurance) {
            InsuranceCoverage::firstOrCreate([
                'name' => 'Doenças Graves',
                'insurance_type_id' => $insurance->id,
                'mandatory' => false,
            ]);
        }
    }

    public function down(): void
    {
        $insurance = InsuranceType::where('slug', 'home-life')->first();

        if ($insurance) {
            InsuranceCoverage::where('name', 'Doenças Graves')
                ->where('insurance_type_id', $insurance->id)
                ->delete();
        }
    }
};
