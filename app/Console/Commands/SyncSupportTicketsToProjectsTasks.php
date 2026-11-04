<?php

namespace App\Console\Commands;

use App\Models\SupportTicket;
use App\Services\Tickets\ProjectsTasksTicketSync;
use Illuminate\Console\Command;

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

    public function handle(): int
    {
        if (! ProjectsTasksTicketSync::isConfigured()) {
            $this->info('Integração com o ProjectsTasks desligada (PROJECTSTASKS_TICKETS_URL/SECRET vazios).');

            return self::SUCCESS;
        }

        // LF-100391 Slice 2: the same gate as every push, so a deferred card is not created here.
        $pending = ProjectsTasksTicketSync::whereAllowsCard(SupportTicket::query())
            ->where(fn ($q) => $q->whereNull('projectstasks_task_id')
                ->orWhereNull('projectstasks_synced_status')
                ->orWhereColumn('projectstasks_synced_status', '!=', 'status'))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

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
