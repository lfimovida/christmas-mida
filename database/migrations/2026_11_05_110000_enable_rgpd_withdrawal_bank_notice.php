<?php

use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1598 (André, 04/11) — liga o aviso «RGPD — Aviso aos Bancos de Retirada
 * de Consentimento» nesta versão.
 *
 * A migração 2026_11_01_100000 semeou-o desligado. Só se liga se a definição
 * ainda estiver exatamente como foi semeada: `updated_at = created_at`. Gravar
 * na página Email Settings atualiza o `updated_at`, por isso uma definição que
 * a L&F tenha tocado (ligada, desligada de propósito, destinatários) fica como
 * está. Instalações novas ficam ligadas pelo EmailNotificationTypesSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->first();
        if (! $type) {
            return;
        }

        DB::table('email_notification_settings')
            ->where('email_notification_type_id', $type->id)
            ->where('is_enabled', false)
            ->whereColumn('updated_at', 'created_at')
            ->update(['is_enabled' => true]);
    }

    public function down(): void
    {
        // Sem reversão: não se sabe se estava desligado de origem.
    }
};
