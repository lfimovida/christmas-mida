<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100445 — aviso a quem pediu à Mida o vídeo de um módulo: ficou pronto
 * (ou falhou). Vai para quem fez o pedido (`requested_by` do pedido). A mesma
 * entrada vive no EmailNotificationTypesSeeder — muda as duas.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'academy_video_ready'],
            [
                'name' => 'Vídeo da Formação Gerado pela Mida',
                'description' => 'Quando o vídeo que a Mida gerou a partir de um guião fica pronto (ou a geração falha). Avisa quem pediu o vídeo no módulo da Academia.',
                'category' => 'academy',
                'is_active' => true,
            ]
        );

        // firstOrCreate: uma configuração já gravada na página não é reposta.
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                // LF-100597 — nasce desligado: liga-se na página de Email Settings
                // quando ACADEMY_VIDEO_GENERATION_ENABLED for ligado.
                'is_enabled' => false,
                'recipient_type' => 'user_related',
                'recipient_roles' => null,
                'recipient_emails' => [],
                'user_related_field' => 'requested_by',
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'academy_video_ready')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
