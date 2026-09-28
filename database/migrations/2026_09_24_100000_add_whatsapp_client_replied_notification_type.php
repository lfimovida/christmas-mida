<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-152 — "O cliente respondeu por WhatsApp".
 *
 * Until now an inbound client message was stored and nothing else: it sat in the
 * process waiting for somebody to open the page for an unrelated reason. That is
 * expensive here in a way it is not for email, because Meta only allows a
 * free-text answer for 24 HOURS after the client writes. A question arriving on
 * a Friday evening and read on Monday can no longer be answered on that channel
 * at all.
 *
 * Recipients are resolved in code (the assigned Gestor(a) de Crédito AND the
 * responsible consultant — two people, and the automatic resolution reads only
 * one field), so this row exists for the switch: the house rule is that every
 * email passes through Definições de Email, and the dispatch checks isEnabled()
 * before notifying anyone.
 *
 * Registered by migration as well as the seeder because production is already
 * seeded and the seeder uses firstOrCreate.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'whatsapp_client_replied'],
            [
                'name' => 'Cliente respondeu por WhatsApp',
                'description' => 'Quando um cliente envia uma mensagem de WhatsApp num processo de crédito. Avisa quem trata do processo, com a hora até à qual é possível responder — a Meta só permite resposta em texto livre durante 24 horas.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        // recipient_type "roles" with no roles: the recipients are resolved in
        // code and notified directly. The row is what gives the alert an on/off
        // switch in Definições de Email; leaving roles filled would send a
        // second, duplicate copy to everyone holding the role.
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
        $type = EmailNotificationType::where('key', 'whatsapp_client_replied')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
