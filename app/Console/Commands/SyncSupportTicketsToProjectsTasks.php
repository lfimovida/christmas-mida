<?php

namespace App\Console\Commands;

use App\Models\SupportTicket;
use App\Services\Tickets\ProjectsTasksTicketSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * LF-100391 — a rede de segurança do envio ao ProjectsTasks. O envio normal é
 * feito logo a seguir à resposta que criou o ticket ou lhe mudou o estado; se
 * falhou, o ticket fica sem card (ou com o estado antigo no quadro) e é aqui
 * que volta a ser tentado.
 */
class SyncSupportTicketsToProjectsTasks extends Command
{
    protected $signature = 'tickets:sync-projectstasks {--limit=50}';

    protected $description = 'Envia ao ProjectsTasks os tickets cujo card ou estado ainda não chegou ao quadro';

    /** Last ticket id the previous run looked at. */
    public const CURSOR = 'tickets:sync-projectstasks:cursor';

    public function handle(): int
    {
        if (! ProjectsTasksTicketSync::isConfigured()) {
            $this->info('Integração com o ProjectsTasks desligada (PROJECTSTASKS_TICKETS_URL/SECRET vazios).');

            return self::SUCCESS;
        }

        // LF-100391 Slice 2: the SQL only narrows the candidates (whereMaySync); push() applies
        // the one eligibility rule under the ticket lock. Review of 7e18c8d0b (HIGH, starvation):
        // the --limit window goes round the candidates from where the last run stopped and wraps,
        // so tickets that keep failing can't hold the window and every candidate is tried within
        // ceil(candidates / limit) runs. The cursor lives in the cache (database store); if it is
        // lost the next run starts again from the first id.
        $limit = max(1, (int) $this->option('limit'));
        $cursor = (int) Cache::get(self::CURSOR, 0);
        $candidates = fn () => ProjectsTasksTicketSync::whereMaySync(SupportTicket::query())->orderBy('id');
        $pending = $candidates()->where('id', '>', $cursor)->limit($limit)->get();
        if ($pending->count() < $limit && $cursor > 0) {
            $pending = $pending->concat($candidates()->where('id', '<=', $cursor)->limit($limit - $pending->count())->get());
        }
        Cache::forever(self::CURSOR, $pending->last()?->id ?? 0);

        $sent = 0;
        foreach ($pending as $ticket) {
            if (ProjectsTasksTicketSync::push($ticket)) {
                $sent++;
            }
        }

        $this->info("Tickets enviados ao ProjectsTasks: {$sent} de {$pending->count()}.");

        return $sent === $pending->count() ? self::SUCCESS : self::FAILURE;
    }
}
