<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-343 — a FINE describes several offers (taxa variável 6M/12M, mista, fixa,
 * outros). The extraction now returns one normalized block per scenario; this
 * column stores them so the review the GC saw can be audited later. The flat
 * "mapped" column keeps holding the first scenario, so nothing that read the
 * old shape breaks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fine_extractions', function (Blueprint $table) {
            if (! Schema::hasColumn('fine_extractions', 'scenarios')) {
                $table->json('scenarios')->nullable()->after('mapped');
            }
        });
    }

    public function down(): void
    {
        Schema::table('fine_extractions', function (Blueprint $table) {
            if (Schema::hasColumn('fine_extractions', 'scenarios')) {
                $table->dropColumn('scenarios');
            }
        });
    }
};
