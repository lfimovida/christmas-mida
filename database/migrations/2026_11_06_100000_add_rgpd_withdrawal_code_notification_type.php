<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100642 — o email com o código de uso único que confirma a retirada do
 * consentimento RGPD. Ligado, porque é ele que substitui o NIF como prova;
 * desligado na página Email Settings, a confirmação volta a ser o NIF.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'rgpd_withdrawal_code'],
            [
                'name' => 'RGPD — Código de Confirmação da Retirada de Consentimento',
                'description' => 'Código de uso único que o titular ou proprietário pede na página RGPD para confirmar a retirada do consentimento. Vai só para o próprio, sem cópias. Desligado, a página pede o NIF em vez do código, uma confirmação mais fraca.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        // firstOrCreate: uma configuração já gravada na página não é reposta.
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
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_code')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
