<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-152 — the WhatsApp on/off switch moves from the WHATSAPP_ENABLED env var
 * to a backoffice setting on /admin/definicoes-email, so L&F can stop the
 * channel without a deploy. On by default: production ran with the env flag on,
 * so deploying this changes nothing. `whatsapp_enabled_changed_by` holds the id
 * of whoever last flipped it; the `whatsapp_enabled` row's updated_at is when.
 */
return new class extends Migration
{
    private const ROWS = [
        'whatsapp_enabled' => [
            'value' => 'true',
            'type' => 'boolean',
            'description' => 'Envio por WhatsApp aos clientes (notificações e respostas na conversa do processo). Desligado = não sai nenhuma mensagem WhatsApp; o email continua a ser enviado.',
        ],
        'whatsapp_enabled_changed_by' => [
            'value' => null,
            'type' => 'integer',
            'description' => 'Utilizador que alterou por último o envio por WhatsApp.',
        ],
    ];

    public function up(): void
    {
        foreach (self::ROWS as $key => $row) {
            if (DB::table('general_settings')->where('key', $key)->exists()) {
                continue;
            }

            DB::table('general_settings')->insert($row + [
                'key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('general_settings')->whereIn('key', array_keys(self::ROWS))->delete();
    }
};
