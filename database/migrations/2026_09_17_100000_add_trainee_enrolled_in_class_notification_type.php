<?php

use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-9 — email a comunicar a formação ao formando.
 *
 * Quando um formando é inscrito numa turma (com data de início), passa a
 * receber um email a avisar que tem formação marcada e prestes a começar. Vai
 * para o email do próprio formando (form_email → user_related_field), gerido
 * nas Definições de Email como os outros tipos da academia.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'trainee_enrolled_in_class'],
            [
                'name' => 'Formando Inscrito em Turma',
                'description' => 'Avisa o formando por email de que foi inscrito numa turma e que a formação está marcada / prestes a começar.',
                'category' => 'academy',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                // Vai para o email do próprio formando (endereço dinâmico).
                'recipient_type' => 'user_related',
                'user_related_field' => 'form_email',
                'recipient_roles' => null,
                'recipient_emails' => [],
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'trainee_enrolled_in_class')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
