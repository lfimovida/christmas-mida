<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Services\PropertyDocumentRequestService;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1460 — os três emails do pedido dos documentos do imóvel em Definições de
 * Email (regra da casa: todo o email que sai passa por lá), e o interruptor
 * «pedir automaticamente na escolha do banco» em Administração.
 *
 *  - funding_property_documents_request: ao 1.º titular, com a lista e o link
 *    da página por token (a mesma dos documentos).
 *  - funding_property_documents_reminder: o lembrete (aos 30 dias, ou o
 *    «Lembrar cliente» da gestora), só com o que falta.
 *  - funding_property_documents_submitted: à equipa, quando o cliente carrega
 *    em «Enviar à gestora» — os mesmos destinatários por omissão do
 *    «Cliente submeteu documentos».
 *
 * firstOrCreate: o que um administrador já configurou não é reescrito por um
 * deploy; o seeder (EmailNotificationTypesSeeder) tem as mesmas linhas.
 */
return new class extends Migration
{
    private const CLIENT_TYPES = [
        'funding_property_documents_request' => [
            'name' => 'Pedido de Documentos do Imóvel ao Cliente (Avaliação)',
            'description' => 'Email ao 1.º titular quando escolhe o banco (ou quando a gestora o pede): a lista dos documentos do imóvel que o banco precisa para a avaliação e o link da página de documentos.',
        ],
        'funding_property_documents_reminder' => [
            'name' => 'Lembrete de Documentos do Imóvel em Falta',
            'description' => 'Lembrete ao 1.º titular, 30 dias depois do pedido dos documentos do imóvel ou quando a gestora carrega em «Lembrar cliente», só com os documentos que faltam.',
        ],
    ];

    public function up(): void
    {
        foreach (self::CLIENT_TYPES as $key => $meta) {
            $type = EmailNotificationType::updateOrCreate(
                ['key' => $key],
                $meta + ['category' => 'financing', 'is_active' => true]
            );

            EmailNotificationSetting::firstOrCreate(
                ['email_notification_type_id' => $type->id],
                [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                    'include_supervisor' => false,
                    'include_assigned' => false,
                ]
            );
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_property_documents_submitted'],
            [
                'name' => 'Cliente Enviou os Documentos do Imóvel (Notificação ao Staff)',
                'description' => 'Dispara quando o cliente carrega em «Enviar à gestora» na secção «Imóvel» da página de documentos.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'mixed',
                'recipient_roles' => ['CreditManager', 'CEO'],
                'recipient_emails' => [],
                'user_related_field' => 'creator_id',
                'include_supervisor' => true,
                'include_assigned' => false,
                'include_credit_manager' => true,
            ]
        );

        GeneralSetting::firstOrCreate(
            ['key' => PropertyDocumentRequestService::AUTO_SETTING_KEY],
            [
                'value' => 'true',
                'type' => 'boolean',
                'description' => 'Crédito: pedir ao cliente os documentos do imóvel automaticamente quando ele escolhe o banco. Desligado, a gestora pede-os à mão em «Banco Selecionado».',
            ]
        );
    }

    public function down(): void
    {
        foreach ([...array_keys(self::CLIENT_TYPES), 'funding_property_documents_submitted'] as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
                $type->delete();
            }
        }

        GeneralSetting::where('key', PropertyDocumentRequestService::AUTO_SETTING_KEY)->delete();
    }
};
