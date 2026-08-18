<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-bank response tracking for the "Comunicação com os Bancos" box (LF-118):
 * each bank contacted on a process can individually be marked as having
 * replied, which removes it from the daily reminders. When the last contacted
 * bank replies the channel closes automatically.
 *
 * The two columns on proposals drive the daily reminder itself: the fixed
 * daily hour (set on the first real send to the banks, editable in the box)
 * and the last day a reminder went out (the one-per-day dedupe).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded: the dev server's DB may already carry the table/columns
        // from when the branch was exercised there, without the migrations row.
        if (!Schema::hasTable('proposal_bank_responses')) {
            Schema::create('proposal_bank_responses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
                $table->string('bank_name');
                $table->timestamp('responded_at');
                $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['proposal_id', 'bank_name']);
            });
        }

        Schema::table('proposals', function (Blueprint $table) {
            if (!Schema::hasColumn('proposals', 'banks_daily_reminder_time')) {
                $table->string('banks_daily_reminder_time', 5)->nullable()->after('banks_responded_by');
            }
            if (!Schema::hasColumn('proposals', 'banks_daily_reminder_last_sent_on')) {
                $table->date('banks_daily_reminder_last_sent_on')->nullable()->after('banks_daily_reminder_time');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_bank_responses');

        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn(['banks_daily_reminder_time', 'banks_daily_reminder_last_sent_on']);
        });
    }
};
