<?php

use App\Models\GeneralSetting;
use App\Support\MidaMeetingAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100512 (P1) — quem abre «Reuniões da Mida» e o email da ata.
 *
 *  - `mida_meetings_access_roles`: lista de cargos, por omissão só o CEO
 *    (MidaMeetingAccess::DEFAULT_ROLES). `firstOrCreate`: uma lista já gravada
 *    em Definições Gerais não é reescrita.
 *  - `mida_meeting_minutes`: a ata vai por email a quem pediu a reunião
 *    (user_related → requested_by), LIGADO por omissão (decisão do card). A
 *    mesma entrada vive no EmailNotificationTypesSeeder — muda as duas.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => MidaMeetingAccess::SETTING_KEY],
            [
                'value' => json_encode(MidaMeetingAccess::DEFAULT_ROLES),
                'type' => 'json',
                'description' => 'Cargos que abrem «Reuniões da Mida». Sem cargos escolhidos, ninguém.',
            ]
        );

        if (DB::table('email_notification_types')->where('key', 'mida_meeting_minutes')->exists()) {
            return;
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key' => 'mida_meeting_minutes',
            'name' => 'Mida — Ata da Reunião',
            'description' => 'Aviso, com o link, a quem enviou a Mida à reunião quando a ata fica pronta (o texto da ata fica na plataforma).',
            'category' => 'system',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $typeId,
            'is_enabled' => true,
            'recipient_type' => 'user_related',
            'recipient_roles' => null,
            'recipient_emails' => json_encode([]),
            'user_related_field' => 'requested_by',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('email_notification_types')->where('key', 'mida_meeting_minutes')->value('id');
        if ($id) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $id)->delete();
            DB::table('email_notification_types')->where('id', $id)->delete();
        }

        GeneralSetting::where('key', MidaMeetingAccess::SETTING_KEY)->delete();
    }
};
