<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100391 — os dois emails da caixa de tickets. Ambos DESLIGADOS por
 * omissão: o aviso na plataforma (sino) sai sempre; o email só quando alguém o
 * ligar em Administração → Definições de Email.
 *
 * As mesmas entradas vivem no EmailNotificationTypesSeeder (instalações novas
 * e testes); isto é para as bases de dados que só migram. Muda uma, muda a outra.
 */
return new class extends Migration
{
    private const TYPES = [
        [
            'key' => 'support_ticket_created',
            'name' => 'Tickets — Novo Ticket',
            'description' => 'Email a quem gere os tickets (SuperAdmin e CEO) quando alguém abre um ticket.',
            'setting' => [
                'recipient_type' => 'roles',
                'recipient_roles' => ['SuperAdmin', 'CEO'],
                'user_related_field' => null,
            ],
        ],
        [
            'key' => 'support_ticket_updated',
            'name' => 'Tickets — Resposta ou Mudança de Estado',
            'description' => 'Email ao autor do ticket quando lhe respondem ou quando o estado do ticket muda.',
            'setting' => [
                'recipient_type' => 'user_related',
                'recipient_roles' => null,
                'user_related_field' => 'user_id',
            ],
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
                'category' => 'system',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('email_notification_settings')->insert([
                'email_notification_type_id' => $typeId,
                'is_enabled' => false,
                'recipient_type' => $type['setting']['recipient_type'],
                'recipient_roles' => $type['setting']['recipient_roles'] ? json_encode($type['setting']['recipient_roles']) : null,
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
