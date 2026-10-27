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
        if (! Schema::hasTable('mida_write_actions')) {
            $this->createActions();
        }
        if (! Schema::hasTable('mida_write_action_targets')) {
            // Which processes/leads an action touches, indexed: a withdrawal
            // deletes its actions by key instead of scanning JSON columns.
            Schema::create('mida_write_action_targets', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->unsignedBigInteger('action_id');
                $table->string('kind', 16);
                $table->unsignedBigInteger('target_id');
                $table->primary(['action_id', 'kind', 'target_id']);
                $table->index(['kind', 'target_id']);
            });
        }
    }

    private function createActions(): void
    {
        Schema::create('mida_write_actions', function (Blueprint $table) {
            // Required: consumption is rolled back with a failed write, and
            // MidaWriteGate refuses every write if this table is not InnoDB.
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id');
            $table->string('tool', 64);
            // HMAC-SHA256 (APP_KEY) of the tool and its canonical arguments.
            $table->char('args_hash', 64);
            // Keyed HMAC of the preview the user saw; the confirm replays it.
            $table->char('preview_digest', 64);
            $table->json('process_ids');
            $table->json('lead_ids');
            // Short code the server prints in the delivered action block; the
            // user's confirmation names it (or there is exactly one pending).
            $table->string('reference', 8)->nullable();
            $table->unsignedBigInteger('presented_message_id')->nullable();
            // Keyed HMAC of the server-rendered action block; presented only when
            // the delivered answer contains it.
            $table->char('block_hash', 64)->nullable();
            $table->timestamp('presented_at')->nullable();
            // A newer presentation in the conversation replaces this one.
            $table->timestamp('superseded_at')->nullable();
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
        Schema::dropIfExists('mida_write_action_targets');
        Schema::dropIfExists('mida_write_actions');
    }
};
