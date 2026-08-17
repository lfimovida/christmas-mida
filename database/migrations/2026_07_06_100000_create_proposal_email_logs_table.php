<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proposal_email_logs')) {
            Schema::create('proposal_email_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
                // Key of the EmailNotificationType that generated the email
                // (e.g. rgpd_consent_request, funding_documents_reminder).
                $table->string('email_type_key')->index();
                $table->string('recipient_email');
                $table->string('recipient_name')->nullable();
                $table->string('subject')->nullable();
                // Free-form metadata: reminder_day, days_left, window, consent_id…
                $table->json('context')->nullable();
                // Idempotency key for scheduled reminders — the reminder command
                // skips a send when a log row with the same key already exists.
                $table->string('dedupe_key')->nullable()->index();
                $table->timestamp('sent_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_email_logs');
    }
};
