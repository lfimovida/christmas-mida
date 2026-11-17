<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100154 — o email de verificação do endereço passa pelas Definições de
 * Email. O destinatário é resolvido em código (sempre o próprio endereço a
 * verificar), por isso a linha existe pelo interruptor: "roles" sem funções,
 * para não mandar uma cópia do link a mais ninguém.
 *
 * Registado por migração além do seeder porque produção já está semeada e o
 * seeder usa firstOrCreate.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'email_verification'],
            [
                'name' => 'Verificação do Endereço de Email',
                'description' => 'Quando um utilizador altera o próprio email no perfil: envia-lhe o link para confirmar o endereço novo. Desligado, a alteração de email deixa de exigir verificação (para ninguém ficar sem acesso por um email que não chega).',
                'category' => 'system',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => [],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'email_verification')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
