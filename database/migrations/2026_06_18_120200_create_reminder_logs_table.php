<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotency ledger for scheduled reminders. One row per
     * (type, recipient, client, occurrence, offset) guarantees a given
     * anniversary reminder is sent at most once even if the daily command runs
     * more than once or is replayed.
     */
    public function up(): void
    {
        if (! Schema::hasTable('reminder_logs')) {
            Schema::create('reminder_logs', function (Blueprint $table) {
                $table->id();
                $table->string('reminder_type', 50);            // e.g. client_birthday
                $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('client_nif', 50)->nullable();
                $table->date('occurrence_date');                // the actual anniversary date (this year)
                $table->unsignedSmallInteger('offset_days')->default(0); // lead reminder = N, day-of = 0
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['reminder_type', 'recipient_user_id', 'client_nif', 'occurrence_date', 'offset_days'],
                    'reminder_logs_unique'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_logs');
    }
};
