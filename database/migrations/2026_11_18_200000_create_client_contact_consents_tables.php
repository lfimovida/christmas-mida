<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 — the client's authorisation to be contacted by email and by
 * WhatsApp, for insurance now and real estate later (LF-1774).
 *
 *  - client_contact_consents: append-only history, one row per channel per
 *    answer. The answer in force is the newest row of each channel; no row
 *    means «not asked» (proposals created before this change).
 *  - policyholders.contact_preferences_token: the link the client receives in
 *    the «apólice criada» email to confirm or change the answers.
 *  - insurance_client_email_logs: every automatic email to an insurance client,
 *    sent or held back for lack of authorisation, so the policy page can show
 *    it. Insurance client emails were not logged anywhere before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_contact_consents', function (Blueprint $table) {
            $table->id();
            $table->morphs('consentable');
            $table->string('channel', 16);
            $table->boolean('granted');
            $table->string('source', 32);
            // The exact question the person answered, as shown on screen.
            $table->text('consent_text');
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->index(['consentable_type', 'consentable_id', 'channel', 'id'], 'client_contact_consents_current_idx');
        });

        Schema::table('policyholders', function (Blueprint $table) {
            $table->string('contact_preferences_token', 64)->nullable()->unique();
        });

        Schema::create('insurance_client_email_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_id')->nullable()->constrained('policies')->cascadeOnDelete();
            $table->foreignId('policyholder_id')->nullable()->constrained('policyholders')->cascadeOnDelete();
            $table->string('email_type_key', 100);
            $table->string('recipient_email');
            $table->string('status', 16);
            $table->string('reason', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['policy_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_client_email_logs');

        Schema::table('policyholders', function (Blueprint $table) {
            $table->dropUnique(['contact_preferences_token']);
            $table->dropColumn('contact_preferences_token');
        });

        Schema::dropIfExists('client_contact_consents');
    }
};
