<?php

namespace App\Jobs;

use App\Models\AccountHolder;
use App\Models\PortalRobotRun;
use App\Models\Proposal;
use App\Models\User;
use App\Services\PortalRobot\PortalRobotImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * LF-1560 — arquiva o resultado de uma corrida do robô dos portais (pasta com
 * manifest.json + PDFs) nos documentos de um titular.
 *
 * Fatia 1: quem o corre é o `portal-robot:import` (testes e teste ao vivo).
 * Fatia 2: a sessão transmitida despacha-o no fim da corrida. Uma tentativa:
 * repetir não traria documentos novos (o robô já terminou a sessão no
 * portal), e um segundo import do mesmo PDF fica `duplicate`.
 *
 * Só ids no payload (nunca dados do cliente nem do login).
 */
class ImportPortalRobotResult implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public int $proposalId,
        public int $accountHolderId,
        public string $directory,
        public ?int $requestedBy = null,
        public string $source = 'artisan',
    ) {
    }

    public function handle(): ?PortalRobotRun
    {
        if (! PortalRobotImportService::enabled()) {
            return null;
        }

        $proposal = Proposal::findOrFail($this->proposalId);
        $holder = AccountHolder::findOrFail($this->accountHolderId);
        $by = $this->requestedBy ? User::find($this->requestedBy) : null;

        return PortalRobotImportService::import($proposal, $holder, $this->directory, $by, $this->source);
    }
}
