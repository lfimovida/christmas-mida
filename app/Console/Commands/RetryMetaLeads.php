<?php

namespace App\Console\Commands;

use App\Services\MetaLeads\MetaLeadAdsService;
use Illuminate\Console\Command;

/**
 * LF-100054 (revisão #842) — «tentar de novo» das leads da Meta que falharam
 * todas as tentativas (aviso `meta_lead_failed`). Volta a pô-las na fila do
 * meta-leads:process, com as tentativas a zero.
 *
 *   php artisan meta-leads:retry 12 13
 *   php artisan meta-leads:retry --all
 */
class RetryMetaLeads extends Command
{
    protected $signature = 'meta-leads:retry
                            {ids?* : Ids de meta_lead_events (os do email de aviso)}
                            {--all : Todas as falhadas}';

    protected $description = 'Volta a pôr na fila as leads da Meta que falharam (LF-100054).';

    public function handle(): int
    {
        $ids = array_values(array_filter(array_map('intval', (array) $this->argument('ids'))));

        if ($ids === [] && ! $this->option('all')) {
            $this->error('Indique os ids (do email de aviso) ou --all.');

            return self::INVALID;
        }

        $count = MetaLeadAdsService::retryFailed($this->option('all') ? null : $ids);
        $this->info("Leads da Meta de volta à fila: {$count}");

        return self::SUCCESS;
    }
}
