<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * Fixes the "Invalidez Total E Permanente 60% (Seguro Completo)" coverage
     * to be optional (mandatory = 0) instead of always on.
     */
    public function up(): void
    {
        // Update all coverages containing "Invalidez Total E Permanente 60%" to be non-mandatory
        // These should be optional, only "Seguro Base" coverages should be mandatory
        DB::table('insurance_coverages')
            ->where('name', 'like', '%Invalidez Total E Permanente 60%')
            ->update(['mandatory' => 0]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Reverting would set them back to mandatory, but this is the wrong state
        // so we leave this empty - the correct state is mandatory = 0
    }
};
