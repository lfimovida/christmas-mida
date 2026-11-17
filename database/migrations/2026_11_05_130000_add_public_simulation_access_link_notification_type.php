<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100637 — «Acesso às Simulações (link de uso único)».
 *
 * «Consultar Simulações» deixou de abrir as simulações de quem indica um
 * email ou telefone: envia um link de uso único para o email indicado. É este
 * o tipo desse envio, para o endereço da consulta (form_email), LIGADO por
 * omissão — desligado no painel, a consulta não abre nada a ninguém.
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada
 * (mesmo critério do credit_simulation_sent). A mesma entrada vive no
 * EmailNotificationTypesSeeder — muda as duas.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'public_simulation_access_link'],
            [
                'name' => 'Acesso às Simulações (link de uso único)',
                'description' => 'Link de uso único enviado a quem pede, em «Consultar Simulações», para ver as simulações feitas no site com o seu email.',
                'category' => 'system',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'user_related',
                'recipient_roles' => null,
                'recipient_emails' => [],
                // O endereço indicado na consulta.
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'public_simulation_access_link')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
