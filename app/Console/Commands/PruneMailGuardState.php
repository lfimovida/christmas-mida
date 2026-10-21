<?php

namespace App\Console\Commands;

use App\Support\MailGuardStore;
use Illuminate\Console\Command;

/** LF-100521 — deletes the expired rows of the mail login guard's own store (MailGuardStore). */
class PruneMailGuardState extends Command
{
    protected $signature = 'mail-guard:prune';

    protected $description = 'Apaga as linhas expiradas do travão de logins de email (mail_guard_state / mail_guard_locks)';

    public function handle(): int
    {
        $this->info('Linhas expiradas apagadas: ' . MailGuardStore::prune());

        return self::SUCCESS;
    }
}
