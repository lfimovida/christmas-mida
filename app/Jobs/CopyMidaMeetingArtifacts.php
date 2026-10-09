<?php

namespace App\Jobs;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Services\MidaMeet\WorkerClient;
use App\Services\MidaMeet\WorkerUnavailable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * LF-100512 — copia gravação e transcrição do worker para o disco da
 * plataforma (depois do `ended`, quando a ata chega, e pelo
 * mida-meetings:sync enquanto faltar).
 *
 * Só com `$release` (o mida-meetings:sync, nunca um callback) e só quando
 * MidaMeeting::workerReleasable() — tudo copiado, ata recebida, e o estado
 * final do worker depois da ata ou 10 min de folga — manda o worker apagar a
 * reunião (DELETE /api/meetings/{uuid}). Libertar logo a seguir à ata deitava
 * fora o último `state` do worker, o que traz os tokens gastos na ata.
 */
class CopyMidaMeetingArtifacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $meetingId, public bool $release = false)
    {
    }

    public function handle(MeetingArtifacts $artifacts, WorkerClient $worker): void
    {
        $meeting = MidaMeeting::find($this->meetingId);
        if (! $meeting || $meeting->status !== MidaMeeting::STATUS_ENDED || $meeting->worker_released_at !== null) {
            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit($this->timeout);
        }

        try {
            $complete = $artifacts->copyFromWorker($meeting);
            if (! $complete || ! $this->release || ! $meeting->fresh()->workerReleasable()) {
                return;
            }
            $worker->release($meeting);
            $meeting->forceFill(['worker_released_at' => now()])->save();
        } catch (WorkerUnavailable $e) {
            Log::warning("Reunião da Mida {$meeting->uuid}: artefactos por copiar/libertar — {$e->getMessage()}");
        }
    }
}
