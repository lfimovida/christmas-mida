<?php

namespace App\Console\Commands;

use App\Services\Academy\AcademyTestAutomationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * LF-258 — auto-send the academia evaluation test once a training session ends.
 * Runs frequently from the scheduler; only touches 'aula' schedules whose
 * training has ended within the configured lookback window (never the historic
 * backlog) and that are not yet completed/cancelled.
 *
 * First post-deploy run: use `--dry-run` to see what would be swept, and/or
 * `--since=YYYY-MM-DD` to floor the window at go-live.
 */
class AutoSendAcademyTests extends Command
{
    protected $signature = 'academy:auto-send-tests {--since= : Absolute lower bound (Y-m-d or datetime); nothing before it is touched} {--dry-run : List eligible sessions without completing or sending}';

    protected $description = 'Marca como concluídas as formações (aulas) já terminadas e envia automaticamente o teste de avaliação aos formandos.';

    public function handle(AcademyTestAutomationService $service): int
    {
        $since = $this->option('since') ? Carbon::parse($this->option('since')) : null;
        $dryRun = (bool) $this->option('dry-run');

        $count = $service->autoSendTestsForEndedSessions(null, $since, $dryRun);

        if ($dryRun) {
            $this->info("{$count} formação(ões) elegível(is) (dry-run, nada foi alterado). Ver logs para detalhe.");
            return self::SUCCESS;
        }

        if ($count > 0) {
            $this->info("{$count} formação(ões) concluída(s) automaticamente e teste(s) enviado(s).");
        }

        return self::SUCCESS;
    }
}
