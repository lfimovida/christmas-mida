<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100522 — the fingerprint of a scenario with no rate type used to be
 * `name:<free tab name>`, stored on the proposal in clear. A GC may name a tab
 * after the client, so the name now travels as `name#<sha256(trimmed name)>`
 * (SimulationMapService::scenarioFingerprint).
 *
 * This rewrites the rows already stored so the clear names leave the database
 * and links sent before the change keep resolving. Idempotent: it only touches
 * values that still start with `name:`; a second run finds none.
 */
return new class extends Migration
{
    /** Rows per page; a property so a test can force several pages cheaply. */
    public int $chunk = 1000;

    public function up(): void
    {
        foreach (['bank_choice_scenario_fingerprint', 'bank_selected_scenario_fingerprint'] as $column) {
            DB::table('proposals')
                ->where($column, 'like', 'name:%')
                ->select(['id', $column])
                // By id, not by offset: each page rewrites the column the query
                // filters on, so offset paging (each()) would skip every other page.
                ->chunkById($this->chunk, function ($rows) use ($column) {
                    foreach ($rows as $row) {
                        DB::table('proposals')->where('id', $row->id)->update([
                            $column => 'name#' . hash('sha256', trim(substr((string) $row->{$column}, 5))),
                        ]);
                    }
                });
        }
    }

    public function down(): void
    {
        // The clear names are not recoverable from a hash (that is the point).
    }
};
