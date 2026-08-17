<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets the credit team silence the automatic document reminders on a single
 * process — the client who is waiting on a third party (a bank statement, the
 * Banco de Portugal map) and asked not to be chased weekly.
 *
 * Same shape as the docs_last_rejection_* columns: nullable timestamp plus a
 * nullable author, nullOnDelete so removing a user never blocks a proposal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->timestamp('docs_reminders_paused_at')->nullable()->after('docs_last_rejection_by_user_id');
            $table->foreignId('docs_reminders_paused_by_user_id')
                ->nullable()
                ->after('docs_reminders_paused_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropForeign(['docs_reminders_paused_by_user_id']);
            $table->dropColumn(['docs_reminders_paused_at', 'docs_reminders_paused_by_user_id']);
        });
    }
};
