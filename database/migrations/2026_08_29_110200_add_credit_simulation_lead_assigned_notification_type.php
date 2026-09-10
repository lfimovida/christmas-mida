<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1131 — "Lead do Simulador Atribuída".
 *
 * Atribuir uma lead sem avisar quem a recebeu é atribuir a ninguém: a pessoa
 * teria de abrir a listagem por hábito para descobrir que tem trabalho. Este
 * tipo é o aviso, com a mesma regra da casa dos outros — passa pelas Definições
 * de Email e pode ser desligado no painel sem tocar em código.
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada e
 * o seeder usa firstOrCreate — mesmo critério do new_credit_simulation_lead.
 *
 * DESTINATÁRIO: `user_related` sobre `assigned_user_id`, ou seja, exatamente a
 * pessoa a quem a lead foi atribuída — resolvido a partir do modelo, não de uma
 * lista de papéis, porque o destinatário muda a cada atribuição. Quem atribui é
 * excluído (excludeUserId), para que atribuir a si próprio não gere um email a
 * dizer o que a pessoa acabou de fazer.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'credit_simulation_lead_assigned'],
            [
                'name' => 'Lead do Simulador Atribuída',
                'description' => 'Quando uma lead do simulador de crédito é atribuída a um utilizador, avisa quem a recebeu.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'user_related',
                'recipient_roles' => [],
                'recipient_emails' => [],
                'user_related_field' => 'assigned_user_id',
                'include_supervisor' => false,
                // include_assigned resolve-se por `assigned_id`, campo que esta
                // tabela não tem — a atribuição já é o user_related_field.
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'credit_simulation_lead_assigned')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
