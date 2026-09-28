<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The two owner emails of the property-documents link (Ricardo, 23/09/2026).
 *
 * The same entries live in EmailNotificationTypesSeeder (new installs and
 * tests); these are for databases that only migrate. Change one, change both.
 */
return new class extends Migration
{
    public const TYPES = [
        [
            'key' => 'real_estate_property_documents_request',
            'name' => 'Imobiliário — Pedido de Documentos do Imóvel ao Proprietário',
            'description' => 'Email ao proprietário do imóvel com a lista de documentos pedidos e o link público para os enviar.',
        ],
        [
            'key' => 'real_estate_property_document_rejected',
            'name' => 'Imobiliário — Documento do Imóvel Rejeitado',
            'description' => 'Email ao proprietário quando o consultor rejeita um documento do imóvel, com o motivo e o link para enviar outro.',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $type) {
            if (DB::table('email_notification_types')->where('key', $type['key'])->exists()) {
                continue;
            }

            $typeId = DB::table('email_notification_types')->insertGetId([
                'key' => $type['key'],
                'name' => $type['name'],
                'description' => $type['description'],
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
    }

    public function down(): void
    {
        foreach (self::TYPES as $type) {
            $id = DB::table('email_notification_types')->where('key', $type['key'])->value('id');

            if ($id) {
                DB::table('email_notification_settings')->where('email_notification_type_id', $id)->delete();
                DB::table('email_notification_types')->where('id', $id)->delete();
            }
        }
    }
};
