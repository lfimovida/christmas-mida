<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * Põe os emails para os bancos debaixo do Admin → Definições de Email, como
 * todo o resto do correio da aplicação. Os destinatários NÃO são configuráveis
 * aqui — são os bancos que a Gestora de Crédito escolhe processo a processo —,
 * por isso o que estas entradas dão é o interruptor: `is_enabled` decide se o
 * envio chega a acontecer, e a página passa a listar (e a explicar) os dois
 * tipos de email que saem para fora do grupo.
 */
return new class extends Migration
{
    private const TYPES = [
        [
            'key' => 'documents_sent_to_bank',
            'name' => 'Documentação enviada ao Banco',
            'description' => 'Email da Gestora de Crédito para o banco com a documentação do processo em anexo e o pedido explícito de envio das simulações. Os destinatários são os bancos escolhidos em cada processo; esta definição é o interruptor geral do envio.',
        ],
        [
            'key' => 'bank_daily_reminder',
            'name' => 'Lembrete diário ao Banco',
            'description' => 'Lembrete automático diário aos bancos que ainda não responderam, a partir do dia seguinte ao primeiro envio da documentação. Além deste interruptor geral, a automação tem de ser ligada pela Gestora de Crédito processo a processo — por omissão está desligada.',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $data) {
            $type = EmailNotificationType::updateOrCreate(
                ['key' => $data['key']],
                $data + ['category' => 'financing', 'is_active' => true]
            );

            EmailNotificationSetting::firstOrCreate(
                ['email_notification_type_id' => $type->id],
                [
                    'is_enabled' => true,
                    // The bank addresses come from the process, never from this
                    // page — there is no recipient rule to configure.
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => null,
                    'user_related_field' => 'form_email',
                    'include_supervisor' => false,
                    'include_assigned' => false,
                ]
            );
        }
    }

    public function down(): void
    {
        foreach (self::TYPES as $data) {
            $type = EmailNotificationType::where('key', $data['key'])->first();
            if ($type) {
                EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
                $type->delete();
            }
        }
    }
};
