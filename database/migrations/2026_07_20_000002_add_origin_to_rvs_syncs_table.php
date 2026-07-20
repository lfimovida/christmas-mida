<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records where a snapshot refresh came from.
 *
 * The dashboard mirror can now be written from two places: the "Sincronização
 * RVS" upload, and the monthly commission close (which receives the same five
 * exports). Without this column the history would list both as if they were the
 * same action, and the cards could not tell the user which run produced the
 * figures they are looking at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rvs_syncs', function (Blueprint $table) {
            $table->string('origin', 16)->default('sync')->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('rvs_syncs', function (Blueprint $table) {
            $table->dropColumn('origin');
        });
    }
};
