<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100571 — the highest number ever given to a deleted credit process.
 * Proposal::generateNumber() starts above it, so a deleted process's number is
 * never given again (number links, emails and notifications of that process
 * used to open the new one). One row per scope; only 'credit' exists. Numbers
 * deleted before this migration cannot be recovered: the table starts empty
 * and the existing maximum keeps counting as before.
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
    }

    public function down(): void
    {
        Schema::dropIfExists('process_number_sequences');
    }
};
