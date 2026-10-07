<?php

namespace App\Console\Commands;

use App\Services\ProcessEmail\MailboxRetention;
use Illuminate\Console\Command;

/**
 * LF-100454 — a limpeza diária das caixas de email: a garantia da retenção
 * dos emails sem processo (MailboxRetention::sweep), para TODAS as caixas e
 * utilizadores, seja qual for o estado da caixa. Corre mesmo com o email
 * desligado (PROCESS_EMAIL_ENABLED): o prazo dos dados guardados não depende
 * do interruptor.
 */
class SweepMailboxes extends Command
{
    protected $signature = 'process-email:sweep-mailboxes';

    protected $description = 'Apaga os emails da caixa sem processo fora do prazo, os de quem desligou ou perdeu o acesso, e os ficheiros órfãos.';

    public function handle(): int
    {
        $stats = MailboxRetention::sweep();

        $this->info("Caixas esquecidas: {$stats['forgotten']}; emails apagados pelo prazo: {$stats['pruned']}; ficheiros órfãos apagados: {$stats['orphan_files']}.");

        return self::SUCCESS;
    }
}
