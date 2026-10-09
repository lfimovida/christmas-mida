<?php

namespace App\Console\Commands;

use App\Jobs\CopyMidaMeetingArtifacts;
use App\Jobs\CreateMidaMeetingBot;
use App\Models\MidaMeeting;
use App\Services\MidaMeet\WorkerClient;
use Illuminate\Console\Command;

/**
 * LF-100512 — o que a plataforma tem de voltar a pedir ao worker:
 *  --creates: reuniões ainda sem bot (o worker respondeu 202, ou não
 *             respondeu) → novo POST com o mesmo uuid e token
 *             (CreateMidaMeetingBot; desiste ao fim de create_give_up_minutes);
 *  --copies:  reuniões terminadas cujos ficheiros o worker ainda guarda → copiar
 *             o que falta e, com tudo copiado, libertar o worker
 *             (CopyMidaMeetingArtifacts). Desiste ao fim de COPY_DAYS.
 * Sem worker configurado não faz nada.
 */
class SyncMidaMeetings extends Command
{
    protected $signature = 'mida-meetings:sync {--creates : Repetir as criações pendentes} {--copies : Copiar artefactos e libertar o worker}';

    protected $description = 'Repete as criações de bots pendentes e a cópia dos artefactos das reuniões da Mida (LF-100512)';

    /** Um pedido acabado de fazer pelo ecrã não é repetido logo a seguir. */
    private const CREATE_SETTLE_SECONDS = 45;

    public const COPY_DAYS = 14;

    public function handle(WorkerClient $worker): int
    {
        if (! $worker->configured()) {
            return self::SUCCESS;
        }

        $all = ! $this->option('creates') && ! $this->option('copies');
        $creates = 0;
        $copies = 0;

        if ($all || $this->option('creates')) {
            MidaMeeting::query()
                ->whereIn('status', [MidaMeeting::STATUS_SCHEDULED, MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE])
                ->whereNotNull('callback_token_pending')
                ->where('created_at', '<', now()->subSeconds(self::CREATE_SETTLE_SECONDS))
                ->eachById(function (MidaMeeting $m) use (&$creates) {
                    CreateMidaMeetingBot::dispatch($m->id);
                    $creates++;
                });
        }

        if ($all || $this->option('copies')) {
            MidaMeeting::query()
                ->where('status', MidaMeeting::STATUS_ENDED)
                ->whereNull('worker_released_at')
                ->where('ended_at', '>', now()->subDays(self::COPY_DAYS))
                ->eachById(function (MidaMeeting $m) use (&$copies) {
                    CopyMidaMeetingArtifacts::dispatch($m->id);
                    $copies++;
                });
        }

        $this->info("Criações repetidas: {$creates} · cópias tentadas: {$copies}");

        return self::SUCCESS;
    }
}
