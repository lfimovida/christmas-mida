<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaManualService;
use Illuminate\Console\Command;

/**
 * Re-indexes the user-manual articles into Mida's retrieval store:
 * chunk → embed → store, for every published + Mida-included article.
 *
 * Idempotent — each article's chunks are replaced wholesale on every run.
 *
 *   php artisan mida:ingest-manual
 */
class MidaIngestManual extends Command
{
    protected $signature = 'mida:ingest-manual';

    protected $description = 'Re-index the user manual articles into Mida\'s retrieval store';

    public function handle(MidaManualService $manual): int
    {
        if (! config('services.mida.enabled')) {
            $this->warn('Mida está desativada (MIDA_ENABLED=false) — nada foi indexado.');

            return Command::SUCCESS;
        }

        $this->info('A re-indexar os artigos do manual do utilizador…');

        $summary = $manual->reindexAll();

        $this->newLine();
        $this->info(sprintf(
            'Concluído. Artigos elegíveis: %d, indexados: %d, chunks: %d.',
            $summary['articles'],
            $summary['indexed'],
            $summary['chunks'],
        ));

        return Command::SUCCESS;
    }
}
