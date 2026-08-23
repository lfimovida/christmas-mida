<?php

namespace App\Console\Commands;

use App\Services\Academy\AcademyTestAutomationService;
use Illuminate\Console\Command;

/**
 * LF-258 — auto-send the academia evaluation test once a training session ends.
 * Runs frequently from the scheduler; only touches 'aula' schedules whose
 * training has already ended and that are not yet completed/cancelled.
 */
class AutoSendAcademyTests extends Command
{
    protected $signature = 'academy:auto-send-tests';

    protected $description = 'Marca como concluídas as formações (aulas) já terminadas e envia automaticamente o teste de avaliação aos formandos.';

    public function handle(AcademyTestAutomationService $service): int
    {
        $processed = $service->autoSendTestsForEndedSessions();

        if ($processed > 0) {
            $this->info("{$processed} formação(ões) concluída(s) automaticamente e teste(s) enviado(s).");
        }

        return self::SUCCESS;
    }
}
