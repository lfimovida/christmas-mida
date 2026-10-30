<?php

namespace App\Console\Commands;

use App\Models\MarketingStudioGeneration;
use Illuminate\Console\Command;

/**
 * LF-1558 — a retenção do Estúdio de Marketing (inventário RGPD), diária.
 *
 * Cada pedido (prompt, parâmetros, ficheiros gerados) sai ao fim de
 * services.marketing_studio.retention_days (MARKETING_STUDIO_RETENTION_DAYS,
 * 365 por omissão), contados da criação. O prompt pode nomear uma casa ou uma
 * pessoa; um ano chega para reutilizar uma campanha e não guarda para sempre.
 * Corre com o Estúdio ligado ou não: o que já está no disco sai na data. Um
 * ficheiro que o disco não apagou mantém a linha, e volta a tentar-se no dia
 * seguinte (deleteWithFiles lê o retorno do disco).
 */
class PurgeMarketingStudio extends Command
{
    protected $signature = 'marketing-studio:purge {--dry-run : Só conta, não apaga}';

    protected $description = 'Apaga os pedidos e as imagens do Estúdio de Marketing mais antigos do que a retenção (LF-1558)';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('services.marketing_studio.retention_days', 365));
        $dry = (bool) $this->option('dry-run');
        $deleted = 0;
        $kept = 0;

        MarketingStudioGeneration::where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($dry, &$deleted, &$kept) {
                foreach ($rows as $row) {
                    if ($dry) {
                        $deleted++;

                        continue;
                    }
                    $row->deleteWithFiles() ? $deleted++ : $kept++;
                }
            });

        $this->info(($dry ? '[simulação] ' : '')."Pedidos apagados: {$deleted}; por apagar (o disco recusou): {$kept}.");

        return $kept === 0 ? self::SUCCESS : self::FAILURE;
    }
}
