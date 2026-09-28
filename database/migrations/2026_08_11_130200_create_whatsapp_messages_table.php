<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ledger of every WhatsApp message tied to a credit process (LF-152 Phase 1).
     * Outbound rows are written by WhatsAppService; delivery/read status is later
     * reconciled from Meta's status webhooks. The process detail renders this as
     * the "WhatsApp enviados" panel (mirrors proposal_email_logs).
     */
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            // outbound (we sent) | inbound (Phase 2 — reserved, unused for now).
            $table->string('direction')->default('outbound');
            // Meta message id (wamid...) — the key Meta's status webhooks carry.
            $table->string('wa_message_id')->nullable()->index();
            // Recipient, normalised to +351 E.164 by App\Support\PhoneNumber.
            $table->string('phone');
            // Our notification type key (e.g. rgpd_consent_request).
            $table->string('type_key')->index();
            // Meta-approved template name actually sent.
            $table->string('template_name')->nullable();
            // Rendered PT snapshot of what the client received.
            $table->text('body')->nullable();
            // queued | sent | delivered | read | failed
            $table->string('status')->default('queued');
            // Failure reason (API error body), when status = failed.
            $table->text('error')->nullable();
            $table->foreignId('proposal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('account_holder_id')->nullable()->constrained('account_holders')->nullOnDelete();
            // Consultant / staff link (e.g. process creator) — used by Phase 2.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
