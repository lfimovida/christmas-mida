<?php

namespace App\Console\Commands;

use App\Jobs\CopyMidaMeetingArtifacts;
use App\Jobs\CreateMidaMeetingBot;
use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingMinutes;
use App\Services\MidaMeet\MeetingState;
use App\Services\MidaMeet\WorkerClient;
use App\Services\MidaMeet\WorkerUnavailable;
use Illuminate\Console\Command;

/**
 * LF-100512 — o que a plataforma tem de voltar a pedir ao worker:
 *  --creates:   reuniões ainda sem bot (o worker respondeu 202, ou não
 *               respondeu) → novo POST com o mesmo uuid e token
 *               (CreateMidaMeetingBot; desiste ao fim de create_give_up_minutes);
 *  --copies:    reuniões terminadas cujos ficheiros o worker ainda guarda →
 *               copiar o que falta e, quando MidaMeeting::workerReleasable(),
 *               libertar o worker (DELETE). Desiste ao fim de COPY_DAYS;
 *  --reconcile: reuniões em joining/live sem callback há RECONCILE_MINUTES →
 *               GET /api/meetings/{uuid} e adota o estado do worker; 404 ou
 *               worker sem resposta há UNREACHABLE_HOURS → `failed`.
 * Sem opções faz as três. Sem worker configurado não faz nada (as reuniões
 * presas acabam no expurgo dos 90 dias).
 */
class SyncMidaMeetings extends Command
{
    protected $signature = 'mida-meetings:sync
        {--creates : Repetir as criações pendentes}
        {--copies : Copiar artefactos e libertar o worker}
        {--reconcile : Perguntar ao worker pelas reuniões sem notícias}';

    protected $description = 'Criações pendentes, cópia de artefactos e reconciliação das reuniões da Mida com o worker (LF-100512)';

    /** Um pedido acabado de fazer pelo ecrã não é repetido logo a seguir. */
    private const CREATE_SETTLE_SECONDS = 45;

    public const COPY_DAYS = 14;

    public const RECONCILE_MINUTES = 30;

    public const UNREACHABLE_HOURS = 24;

    public function handle(WorkerClient $worker): int
    {
        if (! $worker->configured()) {
            return self::SUCCESS;
        }

        $all = ! $this->option('creates') && ! $this->option('copies') && ! $this->option('reconcile');
        $counts = ['creates' => 0, 'copies' => 0, 'reconciled' => 0, 'failed' => 0];

        if ($all || $this->option('creates')) {
            MidaMeeting::query()
                ->whereIn('status', [MidaMeeting::STATUS_SCHEDULED, MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE])
                ->whereNotNull('callback_token_pending')
                ->where('creation_requires_reconciliation', false)
                ->where('created_at', '<', now()->subSeconds(self::CREATE_SETTLE_SECONDS))
                ->eachById(function (MidaMeeting $m) use (&$counts) {
                    CreateMidaMeetingBot::dispatch($m->id);
                    $counts['creates']++;
                });
        }

        if ($all || $this->option('reconcile')) {
            $cutoff = now()->subMinutes(self::RECONCILE_MINUTES);
            MidaMeeting::query()
                ->whereIn('status', [MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE])
                // As que ainda esperam pelo bot são do --creates.
                ->where(fn ($q) => $q->whereNull('callback_token_pending')->orWhere('creation_requires_reconciliation', true))
                ->where(fn ($q) => $q->where('last_callback_at', '<', $cutoff)
                    ->orWhere(fn ($q) => $q->whereNull('last_callback_at')->where('created_at', '<', $cutoff)))
                ->eachById(function (MidaMeeting $m) use ($worker, &$counts) {
                    $this->reconcile($m, $worker, $counts);
                });
        }

        if ($all || $this->option('copies')) {
            MidaMeeting::query()
                ->whereIn('status', [MidaMeeting::STATUS_ENDED, MidaMeeting::STATUS_FAILED])
                ->whereNull('worker_released_at')
                ->whereNotNull('generation')
                ->whereNull('data_purged_at')
                ->eachById(function (MidaMeeting $m) use (&$counts) {
                    CopyMidaMeetingArtifacts::dispatch($m->id, true);
                    $counts['copies']++;
                });
        }

        MidaMeeting::whereNotNull('minutes_received_at')->whereNull('notification_sent_at')
            ->where('notification_attempts', '<', 5)->eachById(fn (MidaMeeting $meeting) => MeetingMinutes::retryNotification($meeting));

        $this->info("Criações repetidas: {$counts['creates']} · reconciliadas: {$counts['reconciled']} · dadas como falhadas: {$counts['failed']} · cópias tentadas: {$counts['copies']}");

        return self::SUCCESS;
    }

    private function reconcile(MidaMeeting $meeting, WorkerClient $worker, array &$counts): void
    {
        try {
            $state = $worker->state($meeting);
        } catch (WorkerUnavailable $e) {
            if ($e->httpStatus === 404) {
                $this->markFailed($meeting, 'O worker já não conhece esta reunião.', $counts);

                return;
            }
            $lastContact = $meeting->last_callback_at ?? $meeting->created_at;
            if ($lastContact !== null && $lastContact->lt(now()->subHours(self::UNREACHABLE_HOURS))) {
                $this->markFailed($meeting, 'Sem notícias do worker há mais de '.self::UNREACHABLE_HOURS.' h.', $counts);
            }

            return;
        }

        $status = $state['status'] ?? null;
        if (! in_array($status, [MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE, MidaMeeting::STATUS_ENDED, MidaMeeting::STATUS_FAILED], true)) {
            return;
        }

        $result = MeetingState::apply($meeting, $state);
        $counts['reconciled']++;
        if ($result['just_finished'] && $result['status'] === MidaMeeting::STATUS_ENDED) {
            CopyMidaMeetingArtifacts::dispatch($meeting->id);
        }
    }

    private function markFailed(MidaMeeting $meeting, string $reason, array &$counts): void
    {
        if ($meeting->creation_requires_reconciliation) {
            return;
        }
        MeetingState::apply($meeting, ['status' => MidaMeeting::STATUS_FAILED, 'generation' => $meeting->generation, 'error' => $reason]);
        $counts['failed']++;
    }
}
