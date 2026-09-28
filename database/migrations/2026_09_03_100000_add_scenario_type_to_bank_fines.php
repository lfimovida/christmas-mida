<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100181 — a bank issues ONE FINE PER SCENARIO (taxa variável 6M, 12M,
 * mista, fixa, outros — the five of LF-343). Until now `bank_fines` only knew
 * the bank, so submitting the second FINE of the same bank deleted the first
 * one's row AND its file: the "one submitted FINE per bank" de-duplication of
 * the #187 review.
 *
 * The column makes the scenario part of a FINE's identity, so the de-dup key
 * becomes (proposal, bank, scenario) and both offers survive.
 *
 * NULL keeps meaning "scenario not identified" — every row that existed before
 * this migration, plus any FINE whose extraction found no scenario. The
 * simulation map falls back to those, so old processes render exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_fines', function (Blueprint $table) {
            if (! Schema::hasColumn('bank_fines', 'scenario_type')) {
                $table->string('scenario_type', 32)->nullable()->after('bank_name');
                // The de-dup lookup and the map's per-scenario resolution both
                // filter proposal + bank + scenario. No UNIQUE: the rule lives in
                // the application because SQL treats every NULL as distinct, which
                // would let two "scenario not identified" FINEs of one bank through.
                $table->index(['proposal_id', 'bank_contact_id', 'scenario_type'], 'bank_fines_proposal_bank_scenario_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('bank_fines', function (Blueprint $table) {
            if (Schema::hasColumn('bank_fines', 'scenario_type')) {
                $table->dropIndex('bank_fines_proposal_bank_scenario_idx');
                $table->dropColumn('scenario_type');
            }
        });
    }
};
