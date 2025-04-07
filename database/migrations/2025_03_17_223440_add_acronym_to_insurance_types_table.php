<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('insurance_types', function (Blueprint $table) {
            if (!Schema::hasColumn('insurance_types', 'acronym')) {
                $table->string('acronym')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('insurance_types', function (Blueprint $table) {
            $table->dropColumn('acronym');
        });
    }
};
