<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Submeter documentos» on the owner's page (Ricardo, 23/09/2026): what he
 * uploads is a draft until he submits it, and the submission tells the
 * consultant — credit's flow, for the property documents.
 *
 * 1. Owner files sent before this change were visible to the consultant
 *    straight away; mark them submitted so they do not turn into invisible
 *    drafts.
 * 2. The consultant's notice. The same entry lives in EmailNotificationTypesSeeder
 *    (new installs and tests); change one, change both.
 */
return new class extends Migration
{
    public const TYPE = [
        'key' => 'real_estate_property_documents_submitted',
        'name' => 'Imobiliário — Proprietário Submeteu Documentos (Notificação ao Consultor)',
        'description' => 'Avisa o consultor responsável quando o proprietário submete documentos do imóvel para validação.',
    ];

    public function up(): void
    {
        DB::table('documents')
            ->where('document_type', 'property_document')
            ->whereNull('created_by')
            ->whereNull('submitted_at')
            ->update(['submitted_at' => DB::raw('created_at')]);

        if (DB::table('email_notification_types')->where('key', self::TYPE['key'])->exists()) {
            return;
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key' => self::TYPE['key'],
            'name' => self::TYPE['name'],
            'description' => self::TYPE['description'],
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
            'user_related_field' => 'assigned_user_id',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('email_notification_types')->where('key', self::TYPE['key'])->value('id');

        if ($id) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $id)->delete();
            DB::table('email_notification_types')->where('id', $id)->delete();
        }
    }
};
