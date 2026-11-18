<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tipos de email do consentimento RGPD nas propostas de seguro (LF-1113, fase
 * 1b). Passam por Admin → Definições de Email, como manda a regra da casa. A
 * mesma lista vive no EmailNotificationTypesSeeder (instalações novas e
 * testes); aqui é para as bases que só migram.
 */
return new class extends Migration
{
    public const TYPES = [
        [
            'key' => 'insurance_rgpd_consent_request',
            'name' => 'Seguros — Pedido de Consentimento RGPD à Pessoa',
            'description' => 'Email ao tomador / pessoa segura com o link público para dar (ou recusar) o consentimento RGPD de uma proposta de seguro.',
            'category' => 'proposals',
            'setting' => ['recipient_type' => 'user_related', 'user_related_field' => 'form_email'],
        ],
        [
            'key' => 'insurance_rgpd_consent_rejected',
            'name' => 'Seguros — Consentimento RGPD Recusado ou Retirado (Notificação ao Consultor)',
            'description' => 'Avisa o criador e o responsável da proposta de seguro quando uma pessoa recusa (ou retira) o consentimento RGPD.',
            'category' => 'proposals',
            'setting' => ['recipient_type' => 'user_related', 'user_related_field' => 'creator_id', 'include_assigned' => true],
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
                'category' => $type['category'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('email_notification_settings')->insert([
                'email_notification_type_id' => $typeId,
                'is_enabled' => true,
                'recipient_type' => $type['setting']['recipient_type'],
                'recipient_roles' => null,
                'recipient_emails' => json_encode([]),
                'user_related_field' => $type['setting']['user_related_field'],
                // «ao criador e ao responsável» (assigned_id da proposta)
                'include_assigned' => $type['setting']['include_assigned'] ?? false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('email_notification_types')
            ->whereIn('key', array_column(self::TYPES, 'key'))
            ->pluck('id');

        DB::table('email_notification_settings')->whereIn('email_notification_type_id', $ids)->delete();
        DB::table('email_notification_types')->whereIn('id', $ids)->delete();
    }
};
