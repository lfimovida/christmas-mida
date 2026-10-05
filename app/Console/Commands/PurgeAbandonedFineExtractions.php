<?php

namespace App\Console\Commands;

use App\Http\Controllers\ProcessManagementController;
use App\Models\FineExtraction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100130 — limpeza das análises de FINE abandonadas.
 *
 * «Analisar FINE» grava o PDF no disco privado e cria a FineExtraction ANTES da
 * confirmação. O «Cancelar» do diálogo apaga-os (cancelAnalysedFine), mas um
 * separador fechado, uma ligação caída ou um erro nunca enviam esse pedido:
 * sem esta limpeza o PDF — que traz nome, NIF e taxas do cliente — ficava para
 * sempre sem BankFine que o referisse.
 *
 * Apanha as linhas com ficheiro (`stored_path`) criadas há mais de 24 h cujo
 * ficheiro NENHUMA FINE submetida usa (bank_fines.path). Apaga o ficheiro e
 * limpa o que o modelo leu; a linha fica em `abandoned` (custo de tokens e
 * histórico). Uma análise aplicada nunca é tocada. O expurgo RGPD continua a
 * apagar a pasta fines/{processo} inteira, com ou sem linha.
 */
class PurgeAbandonedFineExtractions extends Command
{
    protected $signature = 'fines:purge-abandoned
                            {--dry-run : Mostra o que seria apagado, sem apagar}';

    protected $description = 'Apaga o PDF e os dados lidos de análises de FINE com mais de 24 h que nunca foram submetidas.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subHours(FineExtraction::ABANDON_AFTER_HOURS);

        $purged = 0;
        $kept = 0;
        $failed = 0;

        // As aplicadas (bank_fines.path == stored_path) ficam fora da consulta por
        // um NOT EXISTS: não são reavaliadas todos os dias. O isApplied() abaixo
        // só apanha a corrida «aplicada entre a consulta e o ciclo».
        FineExtraction::whereNotNull('stored_path')
            ->whereNull('purged_at')
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('bank_fines')
                    ->whereColumn('bank_fines.proposal_id', 'fine_extractions.proposal_id')
                    ->whereColumn('bank_fines.path', 'fine_extractions.stored_path');
            })
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($dryRun, &$purged, &$kept, &$failed) {
                foreach ($rows as $row) {
                    if ($row->isApplied()) {
                        $kept++;

                        continue;
                    }
                    if ($dryRun) {
                        $purged++;
                        $this->line(sprintf(
                            '  #%d proposal %s created %s %s %s',
                            $row->id,
                            $row->proposal_id,
                            $row->created_at,
                            $row->stored_path,
                            $this->sizeOf($row->stored_path),
                        ));

                        continue;
                    }
                    if ($row->discardUnapplied(FineExtraction::STATUS_ABANDONED)) {
                        $purged++;
                    } else {
                        $failed++;
                    }
                }
            });

        $verb = $dryRun ? 'would purge' : 'purged';
        Log::info("fines:purge-abandoned {$verb} {$purged} abandoned FINE analyses", ['kept_applied' => $kept, 'failed' => $failed]);
        $this->info("{$verb}: {$purged}; kept (applied): {$kept}; failed: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function sizeOf(string $path): string
    {
        try {
            $disk = Storage::disk(ProcessManagementController::FINE_DISK);

            return $disk->exists($path) ? $disk->size($path).' B' : '(file missing)';
        } catch (\Throwable) {
            return '(size unknown)';
        }
    }
}
