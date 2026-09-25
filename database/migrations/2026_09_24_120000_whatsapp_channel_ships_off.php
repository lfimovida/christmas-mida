<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-152 — the WhatsApp channel now ships OFF, and reverses 2026_09_23_000000.
 *
 * That migration created `whatsapp_enabled` as TRUE, reasoning that production
 * already ran with the env flag on so the switch should change nothing. The
 * reasoning did not survive contact with the page: an environment WITHOUT Meta
 * credentials cannot send anything, so a switch reading "ligado" there was
 * describing a channel that does not work — and it sat next to eight per-type
 * selectors reading "Email", which is the state that actually decided the
 * outcome. Two controls, one of them lying, and the honest one hidden.
 *
 * Off by default fixes both halves. The switch means what it says, and turning
 * it on is the single deliberate act that opens the channel: the controller
 * routes every WhatsApp-capable notification type through it at the same time,
 * so nobody has to remember eight selectors afterwards (a forgotten one never
 * sends, and never says why).
 *
 * Deliberately NOT setting the per-type channels here. They are already 'email'
 * everywhere, and flipping them from a migration would be the very thing this
 * change exists to prevent — the channel opening because a deploy ran, rather
 * than because somebody decided.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('general_settings')->updateOrInsert(
            ['key' => 'whatsapp_enabled'],
            [
                'value'       => 'false',
                'type'        => 'boolean',
                'description' => 'Envio por WhatsApp aos clientes. Ao ligar, todos os avisos ao cliente com modelo aprovado passam a sair por email e WhatsApp; ao desligar, voltam a sair só por email.',
                'updated_at'  => now(),
                'created_at'  => now(),
            ]
        );

        // The switch is off, so no type may claim otherwise. Anything left on
        // "Email + WhatsApp" here would promise an envio that cannot happen.
        $keys = array_keys(config('services.whatsapp.templates', []));
        if (!empty($keys)) {
            EmailNotificationSetting::whereIn(
                'email_notification_type_id',
                EmailNotificationType::whereIn('key', $keys)->pluck('id')
            )->where('channel', '!=', 'email')->update(['channel' => 'email']);
        }
    }

    /**
     * Back to the previous default. The per-type channels are not restored:
     * this migration does not know which of them were deliberate.
     */
    public function down(): void
    {
        DB::table('general_settings')
            ->where('key', 'whatsapp_enabled')
            ->update(['value' => 'true', 'updated_at' => now()]);
    }
};
