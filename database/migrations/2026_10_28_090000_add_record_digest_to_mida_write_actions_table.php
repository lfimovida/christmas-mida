<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keyed digest of the full source rows of a Mida write action, taken at
 * preview time (MidaWriteGate::recordDigest). A confirmed write recomputes it
 * under its row locks and refuses (STALE) on any difference. Existing actions
 * have none: they expire within minutes, and MidaWriteGate refuses writes
 * until this column exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mida_write_actions') && ! Schema::hasColumn('mida_write_actions', 'record_digest')) {
            Schema::table('mida_write_actions', function (Blueprint $table) {
                $table->char('record_digest', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mida_write_actions') && Schema::hasColumn('mida_write_actions', 'record_digest')) {
            Schema::table('mida_write_actions', fn (Blueprint $table) => $table->dropColumn('record_digest'));
        }
    }
};
