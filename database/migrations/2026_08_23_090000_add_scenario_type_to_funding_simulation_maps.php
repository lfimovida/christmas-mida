<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-343 — the five named rate scenarios of the Mapa de Simulações
 * (taxa variável 6 meses, taxa variável 12 meses, taxa mista, taxa fixa,
 * outros). Extends the existing scenario mechanism (scenario_index +
 * scenario_name) rather than forking a parallel one: a scenario now also
 * carries a TYPE, which is what the FINE extraction fills.
 *
 * Backward compatible on purpose — maps filled before this migration keep
 * scenario_type NULL and go on rendering under their scenario_name
 * ("multiopções" scenarios of Transferência processes, LF-303).
 *
 * Two more per-row columns:
 *  - estrutura_taxa: the rate STRUCTURE in words ("Fixa 24 meses a 3,1%, depois
 *    Euribor 6M + 0,9%"). Decision D2 of the 20/08 meeting forbids showing a
 *    projected future variable instalment, so the map communicates the
 *    structure + spread instead of a number computed from today's Euribor.
 *  - seguro_vida_fonte: provenance of the Seguro de Vida cell. The FINE's own
 *    life-insurance value is never used (Excel row 340 / LF-100079) — the value
 *    comes from our Real Vida simulator, and this column records that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_simulation_maps', 'scenario_type')) {
                $table->string('scenario_type', 32)->nullable()->after('scenario_name');
            }
            if (! Schema::hasColumn('funding_simulation_maps', 'estrutura_taxa')) {
                $table->string('estrutura_taxa')->nullable()->after('euribor');
            }
            if (! Schema::hasColumn('funding_simulation_maps', 'seguro_vida_fonte')) {
                $table->string('seguro_vida_fonte', 32)->nullable()->after('seguro_vida');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            foreach (['scenario_type', 'estrutura_taxa', 'seguro_vida_fonte'] as $column) {
                if (Schema::hasColumn('funding_simulation_maps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
