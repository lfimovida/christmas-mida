<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100372 — os dois interruptores do email dos processos em Definições de
 * Email (regra da casa: todo o email que sai passa por lá).
 *
 *  - process_email_reply: o email que a gestora escreve e envia a partir do
 *    processo, pela SUA caixa. Desligado, o envio é recusado (ela continua a
 *    ver e a ler o fio).
 *  - mailbox_connection_failed: o aviso à gestora de que a caixa dela deixou
 *    de aceitar a palavra-passe e a leitura parou.
 *
 * Destinatários resolvidos em código (a própria gestora / os endereços que
 * ela escreve): recipient_type "roles" sem cargos, para a linha ser só o
 * interruptor e não mandar uma cópia a um cargo inteiro.
 */
return new class extends Migration
{
    private const TYPES = [
        'process_email_reply' => [
            'name' => 'Email da gestora enviado a partir do processo',
            'description' => 'Quando a gestora de crédito escreve ou responde a um email no separador de email do processo. Sai da caixa @lfimovida.pt dela, com o token [LF-n] no assunto. Desligado, a plataforma não envia (o fio continua visível).',
        ],
        'mailbox_connection_failed' => [
            'name' => 'Caixa de email da gestora deixou de ligar',
            'description' => 'Avisa a gestora de crédito de que a caixa de email que ligou à plataforma deixou de aceitar a palavra-passe (foi mudada ou expirou) e que os emails dos processos deixaram de ser lidos até ela a voltar a ligar.',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $key => $meta) {
            $type = EmailNotificationType::updateOrCreate(
                ['key' => $key],
                $meta + ['category' => 'financing', 'is_active' => true]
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
    }
};
