<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100078 — "Email de conclusão de processo para seguros a pedir o feedback".
 *
 * A metade "créditos" deste pedido já está entregue (LF-256, funding_deeded_client);
 * esta é a metade "seguros", destacada para linha própria no Excel de 18/08.
 *
 * Até aqui os dois únicos tipos da categoria policies — policy_created e
 * policy_status_changed — eram ambos para staff. Não existia um único email ao
 * cliente em todo o fluxo de seguros.
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'policy_created_client'],
            [
                'name' => 'Seguro Ativo — Pedido de Feedback (Cliente)',
                'description' => 'Email ao tomador do seguro quando a apólice é emitida, a pedir avaliação no Google. Equivalente, nos seguros, ao pedido de feedback que os créditos enviam na escritura.',
                'category' => 'policies',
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
        $type = EmailNotificationType::where('key', 'policy_created_client')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
