<?php

namespace App\Console\Commands;

use App\Services\PortalRobot\PortalRobotSessionService;
use Illuminate\Console\Command;

/**
 * LF-1628 — closes the portal robot sessions the stream service never
 * reported back on: a live one past the platform's 20-minute ceiling, or a
 * finished one whose `closed` callback did not arrive within 5 minutes.
 * Each gets its history row («saída do robô não confirmada») and the client
 * email. Scheduled every minute (routes/console.php).
 */
class PortalRobotSweep extends Command
{
    protected $signature = 'portal-robot:sweep';

    protected $description = 'Fecha as sessões do robô dos portais sem notícias do serviço: histórico do processo e email ao cliente (LF-1628).';

    public function handle(): int
    {
        $closed = PortalRobotSessionService::sweep();
        if ($closed > 0) {
            $this->info("{$closed} sessão(ões) fechada(s).");
        }

        return self::SUCCESS;
    }
}
