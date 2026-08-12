<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-bank "Valor de Aquisição" row in the Mapa de Simulações. Stored as a string
 * like the other simulation-map cells (may hold formatted values the GC types).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (!Schema::hasColumn('funding_simulation_maps', 'valor_aquisicao')) {
                $table->string('valor_aquisicao')->nullable()->after('loan_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            $table->dropColumn('valor_aquisicao');
        });
    }
};
