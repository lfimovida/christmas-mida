<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 (A, Ricardo 19/11) — an RGPD refusal or withdrawal on an insurance
 * proposal without a policy cancels it at once, but the team decides when its
 * data is erased (it may already be with Real Vida): when the erasure was
 * requested, when the team confirmed it, and when the one 7-day reminder went.
 * Plus that reminder's internal Email Settings type (also in
 * EmailNotificationTypesSeeder for new installs and tests).
 */
return new class extends Migration
{
    public const TYPE = [
        'key' => 'insurance_rgpd_erasure_reminder',
        'name' => 'Seguros — Dados por Apagar Há 7 Dias (Notificação ao Consultor)',
        'description' => 'Lembra o criador e o responsável da proposta de seguro, uma vez, 7 dias depois de uma recusa ou retirada do consentimento RGPD sem a equipa ter confirmado no cartão da proposta se já foi enviada à Real Vida e apagado os dados.',
        'category' => 'proposals',
    ];

    public function up(): void
    {
        Schema::table('insurance_proposals', function (Blueprint $table) {
            $table->timestamp('rgpd_erasure_requested_at')->nullable();
            $table->timestamp('rgpd_erasure_confirmed_at')->nullable();
            $table->timestamp('rgpd_erasure_reminded_at')->nullable();
        });

        if (DB::table('email_notification_types')->where('key', self::TYPE['key'])->exists()) {
            return;
        }
        $typeId = DB::table('email_notification_types')->insertGetId(self::TYPE + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $typeId,
            'is_enabled' => true,
            'recipient_type' => 'user_related',
            'recipient_roles' => null,
            'recipient_emails' => json_encode([]),
            'user_related_field' => 'creator_id',
            'include_assigned' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $ids = DB::table('email_notification_types')->where('key', self::TYPE['key'])->pluck('id');
        DB::table('email_notification_settings')->whereIn('email_notification_type_id', $ids)->delete();
        DB::table('email_notification_types')->whereIn('id', $ids)->delete();

        Schema::table('insurance_proposals', function (Blueprint $table) {
            $table->dropColumn(['rgpd_erasure_requested_at', 'rgpd_erasure_confirmed_at', 'rgpd_erasure_reminded_at']);
        });
    }
};
