<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100383 — the owner's email on «Concluir e aprovar» (Ricardo, 28/09/2026).
 *
 * The same entry lives in EmailNotificationTypesSeeder (new installs and
 * tests); this is for databases that only migrate. Change one, change both.
 */
return new class extends Migration
{
    private const KEY = 'real_estate_property_documents_approved';

    public function up(): void
    {
        if (DB::table('email_notification_types')->where('key', self::KEY)->exists()) {
            return;
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key' => self::KEY,
            'name' => 'Imobiliário — Documentos do Imóvel Aprovados',
            'description' => 'Email ao proprietário quando o consultor conclui e aprova os documentos do imóvel.',
            'category' => 'real_estate',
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
            'user_related_field' => 'form_email',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('email_notification_types')->where('key', self::KEY)->value('id');

        if ($id) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $id)->delete();
            DB::table('email_notification_types')->where('id', $id)->delete();
        }
    }
};
