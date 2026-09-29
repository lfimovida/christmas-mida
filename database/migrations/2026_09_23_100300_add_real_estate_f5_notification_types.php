<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Os três emails da F5 (LF-100244).
 *
 * Como sempre nesta casa, nenhum envio é feito por `Mail::send` directo: todos
 * passam por Administração → Definições de Email (regra
 * [[lf-emails-via-settings-rule]]), e portanto todos precisam de um tipo.
 *
 * As mesmas entradas vivem no `EmailNotificationTypesSeeder` (instalações
 * novas e testes); aqui é para as bases que só migram. Muda numa, muda na outra.
 */
return new class extends Migration
{
    public const TYPES = [
        [
            'key' => 'real_estate_offer_received',
            'name' => 'Imobiliário — Proposta de Compra Recebida (Notificação ao Consultor)',
            'description' => 'Avisa o consultor responsável quando entra uma proposta de compra pelo link público. A proposta fica RECEBIDA, à espera de ser registada por ele.',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'user_related_field' => 'assigned_user_id'],
        ],
        [
            'key' => 'real_estate_offer_choice_request',
            'name' => 'Imobiliário — Escolha de Proposta pelo Proprietário',
            'description' => 'Email ao proprietário do imóvel com o link público onde vê as propostas registadas, escolhe uma e descarrega o registo de propostas.',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'user_related_field' => 'form_email'],
        ],
        [
            'key' => 'real_estate_cpcv_signature_request',
            'name' => 'Imobiliário — Pedido do CPCV Assinado',
            'description' => 'Email com o link público para enviar o CPCV assinado. O documento que chega por aqui fica RECEBIDO até o consultor o validar.',
            'category' => 'real_estate',
            'setting' => ['recipient_type' => 'user_related', 'user_related_field' => 'form_email'],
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
