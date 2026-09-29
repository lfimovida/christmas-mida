<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ficheiros na conversa WhatsApp do processo (LF-100371).
     *
     * Uma mensagem com anexo — a imagem, o PDF ou a mensagem de voz que o
     * cliente enviou, ou o PDF/imagem que a gestora lhe mandou — passa a guardar
     * o ficheiro no disco privado e a descrevê-lo aqui. Colunas na própria linha
     * e não numa tabela à parte: cada mensagem tem no máximo um ficheiro, e a
     * retirada de consentimento (anonymiseWhatsAppMessages) já varre esta tabela
     * por proposal_id.
     *
     * Sem chaves estrangeiras, de propósito: media_document_id aponta para
     * `documents`, e em dev/prod há tabelas MyISAM (dump de produção) — uma FK
     * para uma delas falha no deploy e deita a app abaixo. Um índice chega.
     */
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            // image | document | audio | video — o tipo que a Meta indicou.
            $table->string('media_type', 16)->nullable()->after('body');
            // Id do ficheiro na Meta: é com ele (e o token) que se descarrega.
            $table->string('media_id', 64)->nullable()->after('media_type');
            // pending | stored | failed | refused | purged
            $table->string('media_status', 16)->nullable()->after('media_id');
            // Caminho no disco privado, gerado por nós (nunca o nome do cliente).
            $table->string('media_path')->nullable()->after('media_status');
            $table->string('media_mime', 100)->nullable()->after('media_path');
            $table->unsignedBigInteger('media_size')->nullable()->after('media_mime');
            // O nome com que o cliente enviou o documento — só para mostrar.
            $table->string('media_original_name')->nullable()->after('media_size');
            $table->char('media_sha256', 64)->nullable()->after('media_original_name');
            $table->unsignedTinyInteger('media_attempts')->default(0)->after('media_sha256');
            $table->timestamp('media_next_attempt_at')->nullable()->after('media_attempts');
            // Código curto escrito por nós (ex.: «http_500», «too_large»).
            $table->string('media_error', 64)->nullable()->after('media_next_attempt_at');
            // O documento do processo criado por «Guardar como documento».
            $table->unsignedBigInteger('media_document_id')->nullable()->after('media_error');

            $table->index(['media_status', 'media_next_attempt_at'], 'wa_msg_media_retry_idx');
            $table->index('media_document_id', 'wa_msg_media_document_idx');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex('wa_msg_media_retry_idx');
            $table->dropIndex('wa_msg_media_document_idx');
            $table->dropColumn([
                'media_type', 'media_id', 'media_status', 'media_path', 'media_mime',
                'media_size', 'media_original_name', 'media_sha256', 'media_attempts',
                'media_next_attempt_at', 'media_error', 'media_document_id',
            ]);
        });
    }
};
