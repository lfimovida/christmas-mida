<?php

namespace App\Console\Commands;

use App\Services\MetaLeads\MetaLeadAdsService;
use Illuminate\Console\Command;

/**
 * LF-100054 — trata as leads da Meta que o webhook registou (meta_lead_events):
 * lê cada uma na Graph API e põe-na no Centro de Leads. Depois apaga as linhas
 * tratadas há mais do que a retenção (só ids da Meta).
 *
 * Com META_LEADS_ENABLED desligado, ou sem o token da página, não chama a Meta.
 */
class ProcessMetaLeads extends Command
{
    protected $signature = 'meta-leads:process {--limit=25 : Máximo de leads por passagem}';

    protected $description = 'Lê na Graph API as leads da Meta (lead ads) por tratar e põe-nas no Centro de Leads (LF-100054).';

    public function handle(MetaLeadAdsService $service): int
    {
        if (! MetaLeadAdsService::canFetch()) {
            $this->line('Integração com a Meta desligada ou sem credenciais: nada a fazer.');

            return self::SUCCESS;
        }

        $counts = $service->processPending(max(1, (int) $this->option('limit')));
        $purged = MetaLeadAdsService::purgeOldEvents();

        $summary = collect($counts)->map(fn ($n, $status) => "{$status}={$n}")->implode(', ');
        $this->info('Leads da Meta: '.($summary !== '' ? $summary : 'nenhuma por tratar')."; linhas antigas apagadas: {$purged}");

        return self::SUCCESS;
    }
}
