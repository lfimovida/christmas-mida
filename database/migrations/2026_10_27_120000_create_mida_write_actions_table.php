<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side confirmation gate for Mida write tools (MidaWriteGate).
 *
 * One row per write preview the chat issued. A write executes only by
 * consuming a row that was presented to the same user in the same conversation,
 * for the same tool and arguments, before it expires. Only keyed hashes and
 * technical ids are stored: never the arguments, the preview or customer text.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mida_write_actions')) {
            return;
        }
        Schema::create('mida_write_actions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id');
            $table->string('tool', 64);
            // HMAC-SHA256 (APP_KEY) of the tool and its canonical arguments.
            $table->char('args_hash', 64);
            // SHA-256 of the preview the user saw; the confirm replays it.
            $table->char('preview_digest', 64);
            $table->json('process_ids');
            $table->json('lead_ids');
            $table->unsignedBigInteger('presented_message_id')->nullable();
            $table->timestamp('presented_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            // State produced by the confirmed write, so the consumed preview in
            // the history stays valid until something else changes the source.
            $table->char('consumed_digest', 64)->nullable();
            $table->char('consumed_record', 64)->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'user_id', 'tool', 'args_hash'], 'mida_write_actions_lookup');
            $table->index(['expires_at', 'consumed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_write_actions');
    }
};
