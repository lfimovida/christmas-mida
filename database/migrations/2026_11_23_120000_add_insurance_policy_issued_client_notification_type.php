<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-101106 — the Email Settings type of the policy variant of «proposta
 * recebida — falta um passo», sent by «Reenviar pedido» once the policy is
 * issued. The same entry lives in EmailNotificationTypesSeeder (new installs
 * and tests). On and to the client, like the type it replaces after issue, so
 * the resend still goes out by email; the channel stays at its default
 * «email» until L&F get the WhatsApp template approved on Meta.
 */
return new class extends Migration
{
    private const KEY = 'insurance_policy_issued_client';

    public function up(): void
    {
        if (DB::table('email_notification_types')->where('key', self::KEY)->exists()) {
            return;
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key' => self::KEY,
            'name' => 'Seguros — Apólice Emitida: Falta um Passo (Cliente)',
            'description' => 'Email (e WhatsApp, com o modelo aprovado na Meta) ao tomador quando o pedido é reenviado depois de emitida a apólice: um só link para confirmar os dados e autorizar o seu tratamento, e escolher como prefere ser contactado.',
            'category' => 'proposals',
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
            'include_assigned' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $ids = DB::table('email_notification_types')->where('key', self::KEY)->pluck('id');

        DB::table('email_notification_settings')->whereIn('email_notification_type_id', $ids)->delete();
        DB::table('email_notification_types')->whereIn('id', $ids)->delete();
    }
};
