<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O email que leva ao proprietário o link para enviar o contrato de angariação
 * assinado (decisão do Ricardo, 22/09/2026).
 *
 * A mesma entrada vive no EmailNotificationTypesSeeder (instalações novas e
 * testes); aqui é para as bases que só migram. Muda numa, muda na outra.
 */
return new class extends Migration
{
    public const TYPE = [
        'key' => 'real_estate_listing_contract_request',
        'name' => 'Imobiliário — Pedido do Contrato de Angariação ao Proprietário',
        'description' => 'Email ao proprietário do imóvel com o link público para rever as condições e enviar o contrato de angariação assinado.',
        'category' => 'real_estate',
        'setting' => ['recipient_type' => 'user_related', 'recipient_roles' => null, 'user_related_field' => 'form_email'],
    ];

    public function up(): void
    {
        $type = self::TYPE;

        if (DB::table('email_notification_types')->where('key', $type['key'])->exists()) {
            return;
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key' => $type['key'],
            'name' => $type['name'],
            'description' => $type['description'],
            'category' => $type['category'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $typeId,
            'is_enabled' => true,
            'recipient_type' => $type['setting']['recipient_type'],
            'recipient_roles' => $type['setting']['recipient_roles'] === null ? null : json_encode($type['setting']['recipient_roles']),
            'recipient_emails' => json_encode([]),
            'user_related_field' => $type['setting']['user_related_field'],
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
