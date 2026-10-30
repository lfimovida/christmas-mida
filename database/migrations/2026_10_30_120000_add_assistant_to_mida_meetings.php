<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100582 — a Mida faz coisas na plataforma durante a reunião, como o
 * organizador. A conversa da reunião (mida_conversations do organizador) e a
 * única ação por confirmar em voz alta: a linha de mida_write_actions e até
 * quando um «sim» dito na reunião a confirma (~2 min).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_meetings')) {
            return;
        }
        Schema::table('mida_meetings', function (Blueprint $table) {
            if (! Schema::hasColumn('mida_meetings', 'assistant_conversation_id')) {
                $table->unsignedBigInteger('assistant_conversation_id')->nullable();
            }
            if (! Schema::hasColumn('mida_meetings', 'assistant_pending_action_id')) {
                $table->unsignedBigInteger('assistant_pending_action_id')->nullable();
            }
            if (! Schema::hasColumn('mida_meetings', 'assistant_pending_expires_at')) {
                $table->timestamp('assistant_pending_expires_at')->nullable();
            }
            // When it was bound, in ms: a «sim» heard before that is not the answer.
            if (! Schema::hasColumn('mida_meetings', 'assistant_pending_bound_ms')) {
                $table->unsignedBigInteger('assistant_pending_bound_ms')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('mida_meetings')) {
            return;
        }
        Schema::table('mida_meetings', function (Blueprint $table) {
            foreach (['assistant_pending_bound_ms', 'assistant_pending_expires_at', 'assistant_pending_action_id', 'assistant_conversation_id'] as $column) {
                if (Schema::hasColumn('mida_meetings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
