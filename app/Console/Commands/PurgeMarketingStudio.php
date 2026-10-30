<?php

namespace App\Console\Commands;

use App\Models\MarketingStudioGeneration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * LF-1558 — a retenção do Estúdio de Marketing (inventário RGPD), diária.
 *
 * Cada pedido (prompt, parâmetros, ficheiros gerados) sai ao fim de
 * services.marketing_studio.retention_days (MARKETING_STUDIO_RETENTION_DAYS,
 * 365 por omissão), contados da criação. O prompt pode nomear uma casa ou uma
 * pessoa; um ano chega para reutilizar uma campanha e não guarda para sempre.
 * Corre com o Estúdio ligado ou não: o que já está no disco sai na data. Um
 * ficheiro que o disco não apagou mantém a linha, e volta a tentar-se no dia
 * seguinte (forceDeleteWithFiles lê o retorno do disco). Inclui as linhas
 * apagadas no histórico (que ficaram só com contagens).
 *
 * Também varre o disco: uma pasta marketing-studio/{user}/{id} sem linha
 * (p.ex. a pessoa foi apagada e as linhas saíram em cascata) é apagada.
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

        MarketingStudioGeneration::withTrashed()->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($dry, &$deleted, &$kept) {
                foreach ($rows as $row) {
                    if ($dry) {
                        $deleted++;

                        continue;
                    }
                    $row->forceDeleteWithFiles() ? $deleted++ : $kept++;
                }
            });

        [$orphans, $orphansKept] = $this->sweepOrphans($dry);
        $kept += $orphansKept;

        $this->info(($dry ? '[simulação] ' : '')."Pedidos apagados: {$deleted}; pastas sem pedido apagadas: {$orphans}; por apagar (o disco recusou): {$kept}.");

        return $kept === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{0: int, 1: int} pastas apagadas, pastas que o disco recusou */
    private function sweepOrphans(bool $dry): array
    {
        $disk = Storage::disk(MarketingStudioGeneration::DISK);
        $deleted = 0;
        $kept = 0;

        foreach ($disk->directories('marketing-studio') as $userDir) {
            foreach ($disk->directories($userDir) as $dir) {
                $userId = (int) basename($userDir);
                $id = (int) basename($dir);
                if (MarketingStudioGeneration::withTrashed()->whereKey($id)->where('user_id', $userId)->exists()) {
                    continue;
                }
                if ($dry) {
                    $deleted++;

                    continue;
                }
                $disk->deleteDirectory($dir) ? $deleted++ : $kept++;
            }
            if (! $dry && $disk->allFiles($userDir) === [] && $disk->directories($userDir) === []) {
                $disk->deleteDirectory($userDir);
            }
        }

        return [$deleted, $kept];
    }
}
