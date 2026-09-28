<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100171 — "Simulação de Crédito Enviada ao Cliente".
 *
 * O passo opcional de contacto do simulador público oferece "receber esta
 * simulação por email". É este o tipo que serve esse envio: vai para o
 * endereço que a pessoa indicou (form_email), gated pelas Definições de Email
 * como todos os outros — desligado no painel, o pedido fica registado na lead
 * mas não sai email nenhum.
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada
 * e o seeder usa firstOrCreate — mesmo critério do new_credit_simulation_lead
 * (2026_08_29_100100).
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'credit_simulation_sent'],
            [
                'name' => 'Simulação de Crédito Enviada ao Cliente',
                'description' => 'Quando alguém pede, no simulador de crédito público, para receber a sua simulação por email.',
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
                // O endereço que a pessoa deixou no formulário.
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'credit_simulation_sent')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
