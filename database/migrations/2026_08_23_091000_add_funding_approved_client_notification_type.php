<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-241 — "Email automático para crédito aprovado".
 *
 * A etapa "Crédito Aprovado" só disparava o alerta interno
 * (funding_stage_changed), que vai para o staff; o cliente ficava a saber pelo
 * consultor, quando este se lembrasse. Este tipo é o email ao cliente.
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada —
 * mesmo critério do client_report_sent (2026_08_14_130000).
 *
 * recipient_type user_related + user_related_field form_email: o destinatário é
 * o email do 1º titular, passado em runtime ao EmailNotificationService — o
 * mesmo mecanismo do funding_deeded_client e do funding_cancelled_client.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_approved_client'],
            [
                'name' => 'Crédito Aprovado (Cliente)',
                'description' => 'Email ao cliente a avisar que o banco aprovou o crédito e que se segue a escritura.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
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
        $type = EmailNotificationType::where('key', 'funding_approved_client')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
