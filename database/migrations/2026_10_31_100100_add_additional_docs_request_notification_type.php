<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1101 — o email «a sua gestora solicitou documentação adicional» em
 * Definições de Email (regra da casa: todo o email que sai passa por lá). Ao
 * 1.º titular, como o resto dos emails do pedido de documentos.
 *
 * firstOrCreate: o que um administrador já configurou não é reescrito por um
 * deploy; o seeder (EmailNotificationTypesSeeder) tem a mesma linha.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_additional_docs_request'],
            [
                'name' => 'Pedido de Documentos Adicionais ao Cliente (Outros documentos)',
                'description' => 'Email ao 1.º titular quando a gestora acrescenta ao processo pedidos de documentos opcionais («Outros documentos»), com a lista e o link da página de documentos. Um email por gravação.',
                'category' => 'financing',
                'is_active' => true,
            ]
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

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'funding_additional_docs_request')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
