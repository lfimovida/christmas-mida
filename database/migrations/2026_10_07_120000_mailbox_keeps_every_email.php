<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100454 — a caixa de email dentro da app: TODOS os emails da caixa ligada
 * (entrada e enviados), não só os de um processo. Regra do André (07/10): a
 * plataforma NÃO é uma cópia da caixa — um email sem processo é só uma linha
 * de ÍNDICE (sem texto, sem anexos); o texto lê-se do servidor ao abrir.
 *
 *  - process_emails.proposal_id passa a aceitar NULL: um email da caixa que
 *    ainda não está ligado a nenhum processo. Só a dona da caixa o vê; quando
 *    ela o liga a um processo (ou o poller o casa por token/resposta), passa a
 *    ser um email do processo como os do #450 e entra na timeline e no expurgo
 *    RGPD desse processo.
 *  - process_emails.matched_by passa a aceitar NULL (sem processo) e ganha o
 *    valor «manual» (ligado à mão pela gestora).
 *  - process_email_attachments NÃO muda: só um email de processo tem anexos
 *    guardados (proposal_id continua obrigatório).
 *  - process_emails.has_attachments / size: o que a linha de índice diz dos
 *    anexos e do tamanho, a partir do cabeçalho.
 *  - índice (user_id, sent_at) para a lista paginada da caixa.
 *
 * Retenção das linhas de índice (App\Services\ProcessEmail\MailboxRetention):
 * apagadas ao desligar a caixa, quando a dona deixa de poder usar a caixa, e
 * ao fim de process_email.mailbox_retention_days (limpeza diária).
 *
 * Dois tipos novos em Definições de Email (regra da casa):
 *  - mailbox_new_email — aviso de email novo na caixa (sino da dona; email e
 *    push DESLIGADOS por omissão);
 *  - mailbox_email_send — o interruptor do envio a partir da caixa (escrever,
 *    responder, encaminhar um email que não é de um processo).
 *
 * Sem chaves estrangeiras (MyISAM em dev/prod).
 */
return new class extends Migration
{
    private const TYPES = [
        'mailbox_new_email' => [
            'name' => 'Email novo na caixa da gestora',
            'description' => 'Quando chega um email novo à caixa de email que a gestora ligou à plataforma. Entra no sino dela (agrupado por remetente e assunto; nunca o texto do email). O email e o push estão desligados por omissão.',
            'setting' => ['is_enabled' => true, 'mail_enabled' => false, 'push_enabled' => false],
        ],
        'mailbox_email_send' => [
            'name' => 'Email da gestora enviado a partir da caixa de email',
            'description' => 'Quando a gestora escreve, responde ou encaminha um email na página Email da plataforma, pela SUA caixa. As respostas a um email de um processo seguem o tipo «Email da gestora enviado a partir do processo». Desligado, a plataforma não envia (a caixa continua visível).',
            'setting' => ['is_enabled' => true],
        ],
    ];

    public function up(): void
    {
        Schema::table('process_emails', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->nullable()->change();
            $table->string('matched_by', 16)->nullable()->change();
        });

        if (! collect(Schema::getIndexes('process_emails'))->contains(fn ($i) => $i['name'] === 'process_emails_user_id_sent_at_index')) {
            Schema::table('process_emails', function (Blueprint $table) {
                $table->index(['user_id', 'sent_at']);
            });
        }

        // A linha de índice (regra do André, 07/10): tem anexos? que tamanho?
        // — do cabeçalho, sem descarregar nada.
        if (! Schema::hasColumn('process_emails', 'has_attachments')) {
            Schema::table('process_emails', function (Blueprint $table) {
                $table->boolean('has_attachments')->default(false)->after('subject');
                $table->unsignedBigInteger('size')->nullable()->after('has_attachments');
            });
        }

        foreach (self::TYPES as $key => $meta) {
            $type = EmailNotificationType::updateOrCreate(
                ['key' => $key],
                ['name' => $meta['name'], 'description' => $meta['description'], 'category' => 'financing', 'is_active' => true]
            );

            $setting = EmailNotificationSetting::firstOrCreate(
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
            if ($setting->wasRecentlyCreated) {
                $setting->forceFill($meta['setting'])->save();
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TYPES) as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
                $type->delete();
            }
        }

        if (Schema::hasColumn('process_emails', 'has_attachments')) {
            Schema::table('process_emails', function (Blueprint $table) {
                $table->dropColumn(['has_attachments', 'size']);
            });
        }
        if (collect(Schema::getIndexes('process_emails'))->contains(fn ($i) => $i['name'] === 'process_emails_user_id_sent_at_index')) {
            Schema::table('process_emails', function (Blueprint $table) {
                $table->dropIndex(['user_id', 'sent_at']);
            });
        }
        // As colunas ficam NULLABLE: voltar a NOT NULL falharia com os emails
        // sem processo que entretanto existam.
    }
};
