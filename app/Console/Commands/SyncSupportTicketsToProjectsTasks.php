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
        // the --limit window goes round the candidates, continuing after the last id the previous
        // run looked at and wrapping, so tickets that keep failing can't hold it. With C
        // candidates (eligible or not: a not-yet-eligible one also takes a slot) each is looked at
        // within ceil(C / limit) runs. The cursor lives in the cache; when it is missing (cache
        // cleared, expired, or a store that does not persist) the start comes from the 15-minute
        // slot of the clock instead, so successive scheduled runs still move round.
        $limit = max(1, (int) $this->option('limit'));
        $ids = ProjectsTasksTicketSync::whereMaySync(SupportTicket::query())->orderBy('id')->pluck('id')->all();
        $cursor = Cache::get(self::CURSOR);
        if (is_int($cursor)) {
            $start = count(array_filter($ids, fn ($id) => $id <= $cursor));
        } else {
            $start = $ids === [] ? 0 : (intdiv(now()->getTimestamp(), 900) * $limit) % count($ids);
        }
        $window = array_slice([...array_slice($ids, $start), ...array_slice($ids, 0, $start)], 0, $limit);
        if ($window !== []) {
            Cache::forever(self::CURSOR, end($window));
        }
        $pending = SupportTicket::whereKey($window)->get()->sortBy(fn ($t) => array_search($t->id, $window, true))->values();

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
