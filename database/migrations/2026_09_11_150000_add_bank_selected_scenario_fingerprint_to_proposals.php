<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1109 — the scenario the client CHOSE must still be the scenario the map
 * highlights.
 *
 * bank_selected_scenario_index is an ARRAY POSITION, like its sent-side twin
 * bank_choice_scenario_index (see the M2 migration of 30/08): the map is
 * delete-and-recreate on every autosave, so deleting a tab renumbers every tab
 * below it. Highlighting "the client's choice" by index alone would then paint
 * a different offer — with different money — as the one the client accepted.
 *
 * This column stores the FINGERPRINT of the chosen scenario at choice time
 * (SimulationMapService::scenarioFingerprint) so the detail page can check the
 * scenario still at that index is the same product and show no highlight when
 * it is not. Nullable: choices made before this column existed keep the
 * index-only check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('proposals', 'bank_selected_scenario_fingerprint')) {
                $table->string('bank_selected_scenario_fingerprint', 255)->nullable()->after('bank_selected_scenario_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (Schema::hasColumn('proposals', 'bank_selected_scenario_fingerprint')) {
                $table->dropColumn('bank_selected_scenario_fingerprint');
            }
        });
    }
};
