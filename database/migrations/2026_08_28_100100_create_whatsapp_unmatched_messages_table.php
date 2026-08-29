<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Holding table for inbound WhatsApp messages we could not attach to a
     * credit process (LF-152 Phase 2): the sender's phone matched no titular,
     * or the message type is not (yet) supported. Nothing is dropped — a
     * client replying from a new number still leaves a trace an admin can
     * inspect, and the wamid stays reserved so Meta's redeliveries are no-ops.
     */
    public function up(): void
    {
        Schema::create('whatsapp_unmatched_messages', function (Blueprint $table) {
            $table->id();
            // Meta message id (wamid...) — unique so redelivered webhooks dedupe.
            $table->string('wa_message_id')->unique();
            // Sender, normalised to E.164 when possible; raw digits otherwise.
            $table->string('phone')->nullable();
            // Meta message type (text, image, audio, document, ...).
            $table->string('message_type')->nullable();
            // Text body (only for type=text).
            $table->text('body')->nullable();
            // Why it landed here: unmatched_phone (number matched no titular)
            // | unsupported_type (media, not text) | unreadable_phone (the
            // sender could not be normalised to E.164 at all).
            $table->string('reason')->default('unmatched_phone');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_unmatched_messages');
    }
};
