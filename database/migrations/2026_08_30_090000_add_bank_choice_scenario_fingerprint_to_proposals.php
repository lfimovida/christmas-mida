<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M2 — the scenario the GC sent must still BE the scenario the client opens.
 *
 * bank_choice_scenario_index is an ARRAY POSITION, not an identity: the map is
 * delete-and-recreate on every autosave, so deleting a tab renumbers every tab
 * below it. A client sent "Taxa fixa" as index 2 could open the link later and
 * be shown whatever ended up at index 2 — a different rate scenario, with
 * different money — and the choice validated against the substituted one, so it
 * went through.
 *
 * The index alone cannot detect that. This column stores a FINGERPRINT of the
 * scenario at send time (its type, or its free name when it has no type) so the
 * page can check that the scenario still at that index is the same product and
 * fail closed when it is not. Nullable: links sent before this column existed
 * carry no fingerprint and keep the index-only check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('proposals', 'bank_choice_scenario_fingerprint')) {
                $table->string('bank_choice_scenario_fingerprint', 255)->nullable()->after('bank_choice_scenario_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (Schema::hasColumn('proposals', 'bank_choice_scenario_fingerprint')) {
                $table->dropColumn('bank_choice_scenario_fingerprint');
            }
        });
    }
};
