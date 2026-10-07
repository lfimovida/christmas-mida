<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100454 — a caixa de email dentro da app: TODOS os emails da caixa ligada
 * (entrada e enviados), não só os de um processo.
 *
 *  - process_emails.proposal_id passa a aceitar NULL: um email da caixa que
 *    ainda não está ligado a nenhum processo. Só a dona da caixa o vê; quando
 *    ela o liga a um processo (ou o poller o casa por token/resposta), passa a
 *    ser um email do processo como os do #450 e entra na timeline e no expurgo
 *    RGPD desse processo.
 *  - process_emails.matched_by passa a aceitar NULL (sem processo) e ganha o
 *    valor «manual» (ligado à mão pela gestora).
 *  - process_email_attachments.proposal_id passa a aceitar NULL pelo mesmo
 *    motivo; o ficheiro de um email sem processo fica em
 *    process-emails/mailbox/{user_id}/ e muda para a pasta do processo quando o
 *    email é ligado.
 *  - índice (user_id, sent_at) para a lista paginada da caixa.
 *
 * Retenção dos emails sem processo (a regra do #450 para os corpos, ver
 * App\Services\ProcessEmail\MailboxRetention): são uma cópia da caixa dela, que
 * continua no servidor de email. Apagados ao desligar a caixa, quando a dona
 * deixa de poder usar a caixa, e ao fim de process_email.mailbox_retention_days.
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
        Schema::table('process_email_attachments', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->nullable()->change();
        });

        if (! collect(Schema::getIndexes('process_emails'))->contains(fn ($i) => $i['name'] === 'process_emails_user_id_sent_at_index')) {
            Schema::table('process_emails', function (Blueprint $table) {
                $table->index(['user_id', 'sent_at']);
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

        if (collect(Schema::getIndexes('process_emails'))->contains(fn ($i) => $i['name'] === 'process_emails_user_id_sent_at_index')) {
            Schema::table('process_emails', function (Blueprint $table) {
                $table->dropIndex(['user_id', 'sent_at']);
            });
        }
        // As colunas ficam NULLABLE: voltar a NOT NULL falharia com os emails
        // sem processo que entretanto existam.
    }
};
