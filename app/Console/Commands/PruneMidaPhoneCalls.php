<?php

namespace App\Console\Commands;

use App\Models\MidaPhoneCall;
use Illuminate\Console\Command;

/**
 * LF-101089 — as chamadas da Mida ao telefone saem ao fim de
 * MIDA_PHONE_CALL_RETENTION_DAYS (90 d), com ou sem processo. As de um
 * processo saem antes, se o consentimento RGPD for retirado
 * (RgpdConsentWithdrawalService::deleteMidaPhoneCalls).
 */
class PruneMidaPhoneCalls extends Command
{
    protected $signature = 'mida-phone:prune {--dry-run}';

    protected $description = 'Apaga as chamadas da Mida ao telefone mais antigas do que a retenção (90 dias).';

    public function handle(): int
    {
        $days = max(1, (int) config('services.mida.phone_clients.retention_days', 90));
        $query = MidaPhoneCall::where('created_at', '<', now()->subDays($days));
        $count = (clone $query)->count();
        if (! $this->option('dry-run')) {
            $query->delete();
        }
        $this->info(($this->option('dry-run') ? 'Por apagar: ' : 'Apagadas: ').$count);

        return self::SUCCESS;
    }
}
