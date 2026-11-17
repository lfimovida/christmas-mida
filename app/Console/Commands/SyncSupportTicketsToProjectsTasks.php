<?php

namespace App\Console\Commands;

use App\Models\SupportTicket;
use App\Services\Tickets\ProjectsTasksTicketSync;
use Illuminate\Console\Command;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-100391 — a rede de segurança do envio ao ProjectsTasks. O envio normal é
 * feito logo a seguir à resposta que criou o ticket ou lhe mudou o estado; se
 * falhou, o ticket fica sem card (ou com o estado antigo no quadro) e é aqui
 * que volta a ser tentado.
 */
class SyncSupportTicketsToProjectsTasks extends Command
{
    use DetectsLostConnections;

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

        // Review of 2ccf1f952 (HIGH-1): one ticket that throws (a failed write after the board
        // answered, a bad row) must not cut the rest of the window, or the tickets after it would
        // never be tried. Each failure is logged by id and exception class only (no message: it
        // can carry SQL bindings) and the ticket stays pending, since nothing was stored for it.
        // Global failures still stop the run: a lost database connection at once, and a window in
        // which every ticket threw is rethrown so the scheduler sees the error.
        $sent = 0;
        $thrown = 0;
        $last = null;
        foreach ($pending as $ticket) {
            try {
                if (ProjectsTasksTicketSync::push($ticket)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                if ($this->causedByLostConnection($e)) {
                    throw $e;
                }
                $thrown++;
                $last = $e;
                Log::warning('ProjectsTasks sweep: ticket failed, will retry', ['ticket_id' => $ticket->id, 'exception' => get_class($e)]);
            }
        }
        if ($last !== null && $thrown === $pending->count()) {
            throw $last;
        }

        $this->info("Tickets enviados ao ProjectsTasks: {$sent} de {$pending->count()}.");

        return $sent === $pending->count() ? self::SUCCESS : self::FAILURE;
    }
}
