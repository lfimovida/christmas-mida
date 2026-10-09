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
 * LF-100512 — depois do `ended` (e outra vez quando a ata chega, e pelo
 * mida-meetings:sync enquanto faltar), copia gravação e transcrição do worker
 * para o disco da plataforma. Quando a plataforma tem tudo (ver
 * MeetingArtifacts::copyFromWorker), manda o worker apagar os ficheiros dele
 * (DELETE /api/meetings/{uuid}). Se a cópia falhou, o worker fica com eles e
 * a cópia volta a ser tentada.
 */
class CopyMidaMeetingArtifacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $meetingId)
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
            if (! $artifacts->copyFromWorker($meeting)) {
                return;
            }
            $worker->release($meeting);
            $meeting->forceFill(['worker_released_at' => now()])->save();
        } catch (WorkerUnavailable $e) {
            Log::warning("Reunião da Mida {$meeting->uuid}: artefactos por copiar/libertar — {$e->getMessage()}");
        }
    }
}
