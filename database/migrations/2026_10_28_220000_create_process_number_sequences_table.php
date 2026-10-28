<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100571 — the highest number ever given to a deleted credit process.
 * Proposal::generateNumber() starts above it, so a deleted process's number is
 * never given again (number links, emails and notifications of that process
 * used to open the new one). One row per scope; only 'credit' exists. Numbers
 * deleted before this migration cannot be recovered: the row starts at the
 * highest number in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('process_number_sequences')) {
            Schema::create('process_number_sequences', function (Blueprint $table) {
                $table->id();
                $table->string('scope', 32)->unique();
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamps();
            });
        }

        // Seed the credit row from the highest numeric credit number in use,
        // so generateNumber() has a row to lock from the first create. Outside
        // the guard and insertOrIgnore: a replay, or a table restored without
        // its row, keeps exactly one.
        $highest = (int) DB::table('proposals')
            ->where('business_sector_id', 2)
            ->whereRaw("number REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(number AS UNSIGNED)'));

        DB::table('process_number_sequences')->insertOrIgnore([
            'scope'       => 'credit',
            'last_number' => $highest,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('process_number_sequences');
    }
};
