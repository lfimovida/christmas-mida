<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100372 + LF-100393 — email dos processos dentro da plataforma.
 *
 * Quatro tabelas:
 *
 *  - user_mailboxes — a caixa @lfimovida.pt que cada gestora liga, com a
 *    palavra-passe CIFRADA (encrypter do Laravel, APP_KEY) e o estado da
 *    leitura (último UID por pasta, falhas seguidas, próxima leitura). Uma por
 *    utilizadora. Desligar apaga a linha — e com ela a credencial.
 *  - process_emails — os emails de um processo, nos dois sentidos: os que
 *    chegaram (resposta a um email nosso ou token [LF-n] no assunto) e os que
 *    ela enviou, da plataforma ou do seu cliente de email. Só texto: o HTML de
 *    um email nunca é guardado nem desenhado.
 *  - process_email_attachments — os anexos desses emails. Só PDF/JPEG/PNG
 *    até 16 MB chegam a ser guardados (disco privado, cifrados); os outros
 *    ficam só como nome e motivo.
 *  - process_email_summaries — o resumo por IA de um processo num dia.
 *
 * SEM chaves estrangeiras, de propósito: em dev/prod (dump de produção) há
 * tabelas MyISAM, e uma FOREIGN KEY para uma delas faz o deploy falhar no
 * arranque. As colunas de ligação ficam indexadas; a limpeza é feita pelo
 * código (desligar a caixa, expurgo RGPD).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('user_mailboxes')) {
            Schema::create('user_mailboxes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->string('email');
                // Cifrada com o encrypter do Laravel (APP_KEY). Rodar a APP_KEY
                // sem reencriptar obriga cada gestora a voltar a ligar a caixa.
                $table->text('password');
                // active | auth_failed
                $table->string('status', 20)->default('active');
                // {"INBOX": {"uidvalidity": 123, "last_uid": 456}, "Sent": {...}}
                $table->json('folders')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('last_polled_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamp('next_poll_at')->nullable()->index();
                $table->unsignedInteger('consecutive_failures')->default(0);
                $table->string('last_error_code', 64)->nullable();
                $table->timestamp('last_error_at')->nullable();
                // Quando a gestora foi avisada de que a caixa deixou de ligar
                // (um aviso por falha, não um por leitura).
                $table->timestamp('alerted_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('process_emails')) {
            Schema::create('process_emails', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('proposal_id')->index();
                // A dona da caixa onde o email foi lido (ou de onde saiu).
                $table->unsignedBigInteger('user_id')->index();
                // in | out
                $table->string('direction', 3);
                // Onde foi lido: INBOX, a pasta dos enviados, ou 'platform'
                // quando saiu da plataforma.
                $table->string('folder', 190)->nullable();
                $table->unsignedBigInteger('imap_uid')->nullable();
                $table->unsignedBigInteger('uid_validity')->nullable();
                $table->string('message_id', 998)->nullable();
                // sha1 do Message-ID normalizado: a chave de deduplicação (o
                // mesmo email lido na caixa de entrada e nos enviados, ou lido
                // de novo depois de uma mudança de UIDVALIDITY).
                $table->char('message_id_hash', 40);
                $table->text('in_reply_to')->nullable();
                $table->text('references')->nullable();
                $table->string('from_email')->nullable();
                $table->string('from_name')->nullable();
                $table->json('to')->nullable();
                $table->json('cc')->nullable();
                $table->string('subject', 500)->nullable();
                $table->mediumText('body_text')->nullable();
                // Como foi ligado ao processo: token | reply | platform
                $table->string('matched_by', 16);
                // O banco que escreveu, quando o remetente é de um banco
                // contactado neste processo.
                $table->string('bank_name')->nullable();
                // Aviso de mensagem grande de mais (guardada sem corpo).
                $table->boolean('truncated')->default(false);
                $table->timestamp('sent_at')->nullable()->index();
                $table->timestamp('read_at')->nullable();
                // Expurgo RGPD: a linha fica, o conteúdo não.
                $table->timestamp('purged_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'message_id_hash']);
                $table->index(['user_id', 'read_at']);
            });
        }

        if (!Schema::hasTable('process_email_attachments')) {
            Schema::create('process_email_attachments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('process_email_id')->index();
                $table->unsignedBigInteger('proposal_id')->index();
                $table->string('original_name')->nullable();
                $table->string('mime', 100)->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->char('sha256', 64)->nullable();
                // process-emails/{proposal_id}/{uuid}.{ext} no disco privado.
                $table->string('path')->nullable();
                // stored | refused | purged
                $table->string('status', 16);
                $table->string('refusal_reason', 32)->nullable();
                // «Guardar como documento»: o documento criado a partir dele.
                $table->unsignedBigInteger('document_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('process_email_summaries')) {
            Schema::create('process_email_summaries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('proposal_id')->index();
                $table->date('day');
                $table->text('summary');
                // Quantos emails e qual o último que o resumo leu: um email
                // novo nesse dia torna-o desatualizado.
                $table->unsignedInteger('email_count');
                $table->unsignedBigInteger('last_email_id');
                $table->unsignedBigInteger('generated_by')->nullable();
                $table->timestamps();

                $table->unique(['proposal_id', 'day']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('process_email_summaries');
        Schema::dropIfExists('process_email_attachments');
        Schema::dropIfExists('process_emails');
        Schema::dropIfExists('user_mailboxes');
    }
};
