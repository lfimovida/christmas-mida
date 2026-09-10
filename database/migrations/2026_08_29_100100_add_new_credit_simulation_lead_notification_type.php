<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1131 — "Nova Lead do Simulador de Crédito".
 *
 * O simulador público capturava leads em silêncio: ninguém era avisado, e a
 * lead ficava à espera que alguém se lembrasse de abrir a listagem. Este tipo é
 * o aviso interno, espelhado no new_funding_proposal (que já faz isto para os
 * pedidos de financiamento vindos do site).
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada e
 * o seeder usa firstOrCreate — mesmo critério do funding_approved_client
 * (2026_08_23_091000).
 *
 * DESTINATÁRIOS POR DEFEITO — decisão em aberto (Francisco): CEO (que também é
 * quem vê a listagem) + CreditManager, que já recebe o new_funding_proposal de
 * todas as leads de crédito vindas do site. Alterável no painel de Definições
 * de Email sem tocar em código.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'new_credit_simulation_lead'],
            [
                'name' => 'Nova Lead do Simulador de Crédito',
                'description' => 'Quando alguém faz uma simulação no simulador de crédito público e deixa contacto.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['CEO', 'CreditManager'],
                'recipient_emails' => [],
                'user_related_field' => null,
                // A lead não tem consultor nem responsável atribuído.
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'new_credit_simulation_lead')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
