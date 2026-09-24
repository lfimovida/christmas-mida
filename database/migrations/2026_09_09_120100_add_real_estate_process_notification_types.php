<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tipos de email do módulo Processos de Imobiliário (LF-1166). Todos passam
 * por Admin → Definições de Email, como manda a regra da casa: nenhum email
 * sai deste módulo sem o interruptor respetivo.
 *
 * A mesma lista vive no EmailNotificationTypesSeeder (instalações novas e
 * testes); aqui é para as bases que só migram.
 */
return new class extends Migration
{
    public const TYPES = [
        [
            'key' => 'real_estate_rgpd_consent_request',
            'name' => 'Imobiliário — Pedido de Consentimento RGPD ao Proprietário',
            'description' => 'Email ao proprietário do imóvel com o link público para assinar o consentimento RGPD do processo de imobiliário.',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'recipient_roles' => null, 'user_related_field' => 'form_email'],
        ],
        [
            'key' => 'real_estate_rgpd_consent_confirmed',
            'name' => 'Imobiliário — Confirmação de Consentimento RGPD ao Proprietário',
            'description' => 'Recibo enviado ao proprietário depois de assinar o consentimento RGPD (prova, Art. 7.º).',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'recipient_roles' => null, 'user_related_field' => 'form_email'],
        ],
        [
            'key' => 'real_estate_rgpd_signed',
            'name' => 'Imobiliário — RGPD Assinado (Notificação ao Consultor)',
            'description' => 'Avisa o consultor responsável pelo processo de imobiliário quando o proprietário assina (ou recusa) o RGPD.',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'recipient_roles' => null, 'user_related_field' => 'assigned_user_id'],
        ],
        [
            'key' => 'real_estate_owner_reminder',
            'name' => 'Imobiliário — Lembrete Diário ao Proprietário',
            'description' => 'Lembrete automático diário ao proprietário enquanto a pendência do processo estiver do lado dele (RGPD, contrato de angariação, documentos, propostas). Também usado pelo disparo manual «Dispara o email agora».',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'recipient_roles' => null, 'user_related_field' => 'form_email'],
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
                'recipient_roles' => $type['setting']['recipient_roles'] === null ? null : json_encode($type['setting']['recipient_roles']),
                'recipient_emails' => json_encode([]),
                'user_related_field' => $type['setting']['user_related_field'],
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
