<?php

namespace App\Console\Commands;

use App\Services\ProcessEmail\MailboxPoller;
use App\Support\ProcessEmailAccess;
use Illuminate\Console\Command;

/**
 * Lê as caixas de email ligadas pelas gestoras (LF-100372). Agendado a cada
 * minuto; cada caixa só é lida quando chega a vez dela (next_poll_at, de
 * process_email.poll_minutes em process_email.poll_minutes, com espera
 * crescente depois de uma falha). Ver App\Services\ProcessEmail\MailboxPoller.
 */
class PollProcessEmails extends Command
{
    protected $signature = 'process-email:poll {--mailbox= : Ler só esta caixa (id), se for a vez dela}';

    protected $description = 'Lê as caixas de email das gestoras (todos os emails; liga aos processos os que têm [LF-n] ou respondem aos nossos).';

    public function handle(MailboxPoller $poller): int
    {
        if (! ProcessEmailAccess::enabled()) {
            $this->line('Email dos processos desligado (PROCESS_EMAIL_ENABLED).');

            return self::SUCCESS;
        }

        $mailboxId = $this->option('mailbox');
        $stats = $poller->pollDue($mailboxId !== null ? (int) $mailboxId : null);

        $this->info("Caixas lidas: {$stats['mailboxes']}; emails novos: {$stats['stored']}; caixas com falha: {$stats['failed']}.");

        return self::SUCCESS;
    }
}
