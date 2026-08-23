<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-242: avisar a Gestora de Crédito (Liliana) por email sempre que um consultor
 * insere (faz upload de) o recibo de uma comissão. Cria o tipo de notificação e a
 * respetiva configuração (gerível pela página Admin -> Configurações de Emails),
 * com destinatário por defeito a função CreditManager e ativo por defeito.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'commission_receipt_uploaded'],
            [
                'name' => 'Recibo de Comissão Inserido',
                'description' => 'Quando um consultor insere (faz upload de) o recibo de uma comissão. Avisa a Gestora de Crédito para dar seguimento ao pagamento.',
                'category' => 'commissions',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['CreditManager'],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'commission_receipt_uploaded')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
