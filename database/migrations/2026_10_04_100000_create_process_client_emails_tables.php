<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1459 — «Enviar email ao cliente» a partir do processo de crédito, com
 * anexos, e a resposta do cliente por link.
 *
 *  - process_client_emails: cada envio (quem, a quem, o quê).
 *  - process_client_email_links: um email por titular destinatário, com o
 *    SEU link de resposta (token, prazo, fecho pela gestora).
 *  - process_client_email_attachments: os ficheiros ligados a esse email — os
 *    carregados na hora (no disco privado, cifrados, debaixo da pasta do
 *    processo), os documentos do processo anexados por id, e os documentos
 *    assinados que o cliente devolveu pelo link.
 *  - o tipo «Email ao cliente a partir do processo» em Definições de Email:
 *    o interruptor (regra da casa: todo o email que sai passa por lá). Os
 *    destinatários escolhem-se no envio, por isso a linha não leva cargos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('process_client_emails')) {
            Schema::create('process_client_emails', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('proposal_id')->index();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('subject', 255);
                $table->text('body')->nullable();
                // [{email, name, kind: holder1|holder2|consultant, cc: bool}]
                $table->json('recipients')->nullable();
                $table->string('status', 20)->default('sending');
                $table->string('error', 500)->nullable();
                // Message-ID da cópia ao consultor (cada titular tem o seu, no link).
                $table->string('message_id', 255)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('purged_at')->nullable();
                $table->timestamps();
            });
        }

        // Um link de resposta POR TITULAR destinatário (revisão B do #529): cada
        // titular recebe o seu email com o seu link; o consultor em cópia não
        // leva link nenhum. O link aceita respostas até expirar ou até a
        // gestora o fechar.
        if (! Schema::hasTable('process_client_email_links')) {
            Schema::create('process_client_email_links', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('process_client_email_id')->index();
                $table->unsignedBigInteger('proposal_id')->index();
                $table->unsignedBigInteger('account_holder_id')->nullable();
                $table->string('recipient_email', 255)->nullable();
                $table->string('recipient_name', 255)->nullable();
                $table->string('status', 20)->default('sending');
                $table->string('error', 500)->nullable();
                $table->string('message_id', 255)->nullable();
                $table->string('token', 64)->nullable()->unique();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamp('last_reply_at')->nullable();
                $table->unsignedInteger('files_count')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('process_client_email_attachments')) {
            Schema::create('process_client_email_attachments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('process_client_email_id')->index();
                $table->unsignedBigInteger('proposal_id')->index();
                // upload | document | reply
                $table->string('source', 20);
                $table->unsignedBigInteger('document_id')->nullable()->index();
                // Só nas respostas: por que link (titular) entrou.
                $table->unsignedBigInteger('process_client_email_link_id')->nullable()->index('pcea_link_id_index');
                $table->string('path', 500)->nullable();
                $table->string('original_name', 255)->nullable();
                $table->string('mime', 100)->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->timestamp('purged_at')->nullable();
                $table->timestamps();
            });
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'process_client_email'],
            [
                'name' => 'Email ao cliente a partir do processo',
                'description' => 'Quando a equipa escreve ao cliente a partir de «Notas sobre o processo» → «Enviar email ao cliente», com anexos (carregados na hora ou documentos do processo) e o botão «Responder com o documento assinado». Sai em nome da Gestora de Crédito atribuída (ou dos financiamentos, sem gestora). Desligado, o envio é recusado.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => [],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'process_client_email')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }

        Schema::dropIfExists('process_client_email_attachments');
        Schema::dropIfExists('process_client_email_links');
        Schema::dropIfExists('process_client_emails');
    }
};
