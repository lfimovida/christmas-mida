<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1409 — lembrete mensal para atualizar a Euribor, a TAEG e o Imposto do
 * Selo dos simuladores (comando reminders:simulator-rates, dia 1 às 08:30).
 *
 * Destinatários por defeito: CEO e Direção Financeira (decisão do André,
 * 20/09/2026). As duas páginas a atualizar (Definições Gerais e Definições do
 * Simulador de Crédito) só abrem para CEO/SuperAdmin: o email não mostra os
 * links a quem não os pode abrir. A mesma entrada vive no
 * EmailNotificationTypesSeeder — muda as duas.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'simulator_rates_monthly_reminder'],
            [
                'name' => 'Lembrete Mensal — Euribor, TAEG e Imposto do Selo',
                'description' => 'No dia 1 de cada mês, lembra de rever os valores usados pelos simuladores: a Euribor do simulador Vida Habitação (Configurações Gerais), o Imposto do Selo e a TAEG (Simulador de Crédito — Valores), com os valores atuais e os links para cada página.',
                'category' => 'reminders',
                'is_active' => true,
            ]
        );

        // firstOrCreate: uma configuração já gravada na página não é reposta.
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['CEO', 'FinancialDirector'],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'simulator_rates_monthly_reminder')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
