<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1773 (19/11) — Email Settings types of the insurance client's contact
 * authorisation. The same list lives in EmailNotificationTypesSeeder (new
 * installs and tests); this is for databases that only migrate. The channel
 * stays at its default «email»: the WhatsApp template still has to be
 * approved on L&F's Meta account; switching to «both» is configuration.
 */
return new class extends Migration
{
    public const TYPES = [
        [
            'key' => 'insurance_proposal_received_client',
            'name' => 'Seguros — Proposta Recebida: Falta um Passo (Cliente)',
            'description' => 'Email (e WhatsApp, com o modelo aprovado na Meta) ao tomador quando a proposta de seguro é submetida: um só link para confirmar os dados e autorizar o seu tratamento, e escolher como prefere ser contactado (email, WhatsApp ou os dois).',
            'category' => 'proposals',
            'setting' => ['recipient_type' => 'user_related', 'user_related_field' => 'form_email'],
        ],
        [
            'key' => 'insurance_contact_refused_all',
            'name' => 'Seguros — Cliente Recusou Todas as Formas de Contacto (Notificação ao Consultor)',
            'description' => 'Avisa o criador e o responsável da proposta de seguro quando o cliente recusa o email e o WhatsApp: sem apólice a proposta é cancelada automaticamente; com apólice, nada é cancelado.',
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
