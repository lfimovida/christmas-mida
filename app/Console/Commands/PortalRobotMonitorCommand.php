<?php

namespace App\Console\Commands;

use App\Services\PortalRobot\PortalRobotMonitor;
use Illuminate\Console\Command;

/**
 * LF-100706 — avisos do robô dos portais no Discord lf-alerts (a cada 5 min)
 * e o resumo diário (--digest, 08:00 Lisboa). Calado com PORTAL_ROBOT_ENABLED
 * desligado ou sem DISCORD_ALERTS_WEBHOOK. --dry-run mostra as mensagens sem
 * enviar ao Discord nem gravar estado (validação em DEV); corre à mão e faz o
 * GET ao /healthz interno do serviço quando ele está configurado.
 */
class PortalRobotMonitorCommand extends Command
{
    protected $signature = 'portal-robot:monitor {--digest : resumo das últimas 24 h} {--dry-run : mostra as mensagens, não envia}';

    protected $description = 'Avisos e resumo diário do robô dos portais no Discord lf-alerts, sem dados de clientes (LF-100706).';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! PortalRobotMonitor::active()) {
            return self::SUCCESS;
        }

        $monitor = new PortalRobotMonitor($dry);
        $messages = $this->option('digest') ? $monitor->digest() : $monitor->run();
        foreach ($messages as $message) {
            $this->line($message);
            $this->line('');
        }

        return self::SUCCESS;
    }
}
