<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1138 — o aviso ao diretor quando alguém se candidata pelo seu microsite.
 *
 * `microsite_recruitment_submitted`: user_related → owner_id do candidato,
 * LIGADO por omissão (o card pede que o diretor seja notificado). A mesma
 * entrada vive no EmailNotificationTypesSeeder — muda as duas. Uma linha já
 * existente (gravada por fora) não é reescrita.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('email_notification_types')->where('key', 'microsite_recruitment_submitted')->exists()) {
            return;
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key' => 'microsite_recruitment_submitted',
            'name' => 'Candidatura pelo Microsite do Diretor',
            'description' => 'Aviso ao diretor quando alguém se candidata à sua equipa através do seu microsite («Junta-te à minha equipa»).',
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
            'user_related_field' => 'owner_id',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('email_notification_types')->where('key', 'microsite_recruitment_submitted')->value('id');
        if ($id) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $id)->delete();
            DB::table('email_notification_types')->where('id', $id)->delete();
        }
    }
};
