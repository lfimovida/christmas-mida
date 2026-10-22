<?php

namespace App\Jobs;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Services\MidaMeet\MeetingLock;
use App\Services\MidaMeet\WorkerClient;
use App\Services\MidaMeet\WorkerUnavailable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * LF-100512 — uma tentativa de pedir ao worker que mande a Mida à reunião,
 * fora do pedido do ecrã (o ecrã mostra `joining` entretanto).
 *
 * Contrato do worker (PR #587): `201 {bot_id}` quando o bot da Recall existe;
 * `202 {status: joining, bot_id: null}` enquanto a Recall o está a criar (até
 * ~5 min, sem capacidade). Em 202, sem resposta, 5xx (menos 502) ou 429 a
 * reunião fica pendente e o mida-meetings:sync (a cada minuto) volta a pedir,
 * com o MESMO uuid e o MESMO token — o worker é idempotente no uuid. Desiste
 * ao fim de services.mida_meet.create_give_up_minutes. 502 (a Recall recusou)
 * e os outros 4xx falham já.
 *
 * As repetições são do agendador e não do `tries` da fila: em dev e prod a
 * fila é `sync`, e um job que atira não volta a correr.
 */
class CreateMidaMeetingBot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $meetingId) {}

    public function handle(WorkerClient $worker): void
    {
        $meeting = MidaMeeting::find($this->meetingId);
        if (! $meeting || $meeting->isFinished() || $meeting->callback_token_pending === null || $meeting->creation_requires_reconciliation) {
            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit($this->timeout);
        }

        $generation = $meeting->generation;
        try {
            $created = $worker->createMeeting($meeting, (string) $meeting->callback_token_pending);
        } catch (WorkerUnavailable $e) {
            if ($e->retryable() && $worker->configured() && ! self::givenUp($meeting)) {
                Log::warning('Mida meeting creation pending', ['meeting' => $meeting->uuid, 'http_status' => $e->httpStatus]);

                return;
            }
            self::fail($meeting, $e->getMessage());

            return;
        }

        $meeting->refresh();
        if ($meeting->generation !== $generation || $meeting->data_purged_at !== null || $meeting->isFinished()) {
            return;
        }
        if (! $created['created']) {
            if (! empty($created['reconciliation_required'])) {
                MeetingLock::run($meeting->id, function () use ($meeting, $generation): void {
                    $locked = MidaMeeting::find($meeting->id);
                    if (! $locked || $locked->generation !== $generation || $locked->data_purged_at || $locked->isFinished() || $locked->bot_id) {
                        return;
                    }
                    $locked->forceFill(['creation_requires_reconciliation' => true])->save();
                    if (! $locked->events()->where('kind', 'error')->where('text', 'Creation requires reconciliation')->exists()) {
                        MidaMeetingEvent::create(['meeting_id' => $locked->id, 'at' => now(), 'kind' => 'error', 'text' => 'Creation requires reconciliation']);
                    }
                });

                return;
            }
            // 202: a Recall ainda está a criar o bot.
            if (self::givenUp($meeting)) {
                self::fail($meeting, 'a Recall não criou o bot a tempo.');
            }

            return;
        }

        MeetingLock::run($meeting->id, function () use ($meeting, $generation, $created): void {
            $meeting->refresh();
            if ($meeting->generation !== $generation || $meeting->data_purged_at !== null || $meeting->isFinished()) {
                return;
            }
            $meeting->forceFill(['bot_id' => $created['bot_id'] ?? $meeting->bot_id, 'creation_requires_reconciliation' => false, 'callback_token_pending' => null])->save();
        });
    }

    public static function givenUp(MidaMeeting $meeting): bool
    {
        $minutes = max(1, (int) config('services.mida_meet.create_give_up_minutes', 15));

        return $meeting->created_at !== null && $meeting->created_at->lt(now()->subMinutes($minutes));
    }

    public static function fail(MidaMeeting $meeting, string $reason): void
    {
        $generation = $meeting->generation;
        MeetingLock::run($meeting->id, function () use ($meeting, $generation, $reason): void {
            $locked = MidaMeeting::find($meeting->id);
            if (! $locked || $locked->data_purged_at || $locked->generation !== $generation || $locked->bot_id) {
                return;
            }
            $fill = ['callback_token_pending' => null];
            // Um callback `failed` do worker pode ter chegado entretanto.
            if (! $locked->isFinished()) {
                $fill += ['status' => MidaMeeting::STATUS_FAILED, 'ended_at' => now()];
            }
            $locked->forceFill($fill)->save();

            MidaMeetingEvent::create([
                'meeting_id' => $locked->id,
                'at' => now(),
                'kind' => 'error',
                'text' => 'A Mida não foi enviada: '.$reason,
            ]);
        });
    }
}
