<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1465 — a transcrição, a pedido, de uma nota de voz da conversa WhatsApp.
 *
 * Duas colunas anuláveis e nada mais: sem chave estrangeira nem índice, para
 * correr igual em InnoDB e em MyISAM (a dev tem tabelas MyISAM). `transcription`
 * é texto do cliente e sai na retirada de consentimento com a mensagem.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_messages')) {
            return;
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('whatsapp_messages', 'transcription')) {
                $table->mediumText('transcription')->nullable();
            }
            if (! Schema::hasColumn('whatsapp_messages', 'transcribed_at')) {
                $table->timestamp('transcribed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            foreach (['transcription', 'transcribed_at'] as $column) {
                if (Schema::hasColumn('whatsapp_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
