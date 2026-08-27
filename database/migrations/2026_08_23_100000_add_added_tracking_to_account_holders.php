<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remember that a titular joined a process that was already running.
 *
 * Until now every account_holder was created together with its proposal, so
 * "when" was the row's created_at and "who" was the process creator. A 2.º
 * titular added halfway (LF-100084) breaks both assumptions: he arrives weeks
 * later, added by whoever was managing the process at the time, and the detail
 * page has to say so — the 1st titular's RGPD and documents are dated from the
 * start of the process and the two must not read as the same moment.
 *
 * NULL keeps its meaning for every existing row: the titular was registered
 * when the process was created, so there is nothing extra to show.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            $table->timestamp('added_at')->nullable()->after('first_holder');
            $table->foreignId('added_by_user_id')->nullable()->after('added_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            $table->dropForeign(['added_by_user_id']);
            $table->dropColumn(['added_at', 'added_by_user_id']);
        });
    }
};
