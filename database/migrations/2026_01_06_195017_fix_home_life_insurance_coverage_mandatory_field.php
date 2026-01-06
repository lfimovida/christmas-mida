<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * Fixes Home Life Insurance coverages to ensure only "Seguro Base" is mandatory.
     * "Seguro Completo" coverages should be optional.
     */
    public function up(): void
    {
        // Get the Home Life Insurance type ID
        $insuranceType = DB::table('insurance_types')
            ->where('slug', 'home-life')
            ->first();

        if ($insuranceType) {
            $insuranceTypeId = $insuranceType->id;

            // Set "Seguro Base" coverages to mandatory
            DB::table('insurance_coverages')
                ->where('insurance_type_id', $insuranceTypeId)
                ->where('name', 'like', '%Seguro Base%')
                ->update(['mandatory' => 1]);

            // Set "Seguro Completo" coverages to non-mandatory
            DB::table('insurance_coverages')
                ->where('insurance_type_id', $insuranceTypeId)
                ->where('name', 'like', '%Seguro Completo%')
                ->update(['mandatory' => 0]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Reverting would set them back to the wrong state
        // so we leave this empty - the correct state is only "Seguro Base" mandatory
    }
};
