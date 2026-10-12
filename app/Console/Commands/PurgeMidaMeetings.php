<?php

namespace App\Console\Commands;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Services\MidaMeet\MeetingLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-100512 — a retenção das reuniões da Mida (inventário RGPD), diária.
 *
 * Contada a partir do FIM da reunião (ended_at; numa reunião que falhou sem
 * fim registado, a criação):
 *   - gravação: 30 dias            → o ficheiro sai, recording_path = null;
 *   - transcrição e eventos: 90 dias → o ficheiro sai, os eventos saem, e o
 *     link da reunião (com a senha) e os nomes dos participantes também.
 * Uma reunião presa em agendada/a entrar/a decorrer há mais de STUCK_DAYS
 * conta como terminada na criação.
 * A ata NUNCA sai daqui (André, 09/10): é o registo de negócio da reunião e
 * fica enquanto a reunião existir; a linha da reunião só se apaga à mão.
 * Os dias vêm de services.mida_meet.retention. Um ficheiro que o disco não
 * apagou mantém o caminho e volta a ser tentado no dia seguinte.
 */
class PurgeMidaMeetings extends Command
{
    /** Uma reunião que nunca terminou conta como terminada ao fim disto. */
    public const STUCK_DAYS = 90;

    protected $signature = 'mida-meetings:purge {--dry-run : Só conta, não apaga}';

    protected $description = 'Apaga gravações (30 d), transcrições, eventos e participantes (90 d) das reuniões da Mida; a ata fica (LF-100512)';

    public function handle(MeetingArtifacts $artifacts): int
    {
        $dry = (bool) $this->option('dry-run');
        $days = (array) config('services.mida_meet.retention', []);
        $recordingCutoff = now()->subDays((int) ($days['recording_days'] ?? 30));
        $transcriptCutoff = now()->subDays((int) ($days['transcript_days'] ?? 90));

        $counts = ['recordings' => 0, 'transcripts' => 0, 'events' => 0, 'kept' => 0];

        // Reuniões terminadas — e as que ficaram presas em agendada/a entrar/a
        // decorrer há mais de STUCK_DAYS (o estado final nunca chegou e a
        // reconciliação não as fechou, p.ex. sem worker configurado): também
        // perdem os dados, a contar da criação. Uma reunião a decorrer de
        // verdade nunca perde nada.
        $stuckCutoff = now()->subDays(self::STUCK_DAYS);
        $finished = fn () => MidaMeeting::query()->where(fn ($q) => $q
            ->whereIn('status', [MidaMeeting::STATUS_ENDED, MidaMeeting::STATUS_FAILED])
            ->orWhere(fn ($q) => $q
                ->whereIn('status', [MidaMeeting::STATUS_SCHEDULED, MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE])
                ->where('created_at', '<', $stuckCutoff)));
        $endedBefore = fn ($query, $cutoff) => $query->where(fn ($q) => $q
            ->where('ended_at', '<', $cutoff)
            ->orWhere(fn ($q) => $q->whereNull('ended_at')->where('created_at', '<', $cutoff)));

        // 1. Gravações.
        $endedBefore($finished(), $recordingCutoff)->whereNotNull('recording_path')
            ->eachById(function (MidaMeeting $m) use ($artifacts, $dry, &$counts) {
                if ($dry) {
                    $counts['recordings']++;

                    return;
                }
                MeetingLock::run($m->id, function () use ($m, $artifacts, &$counts) {
                    $m->refresh();
                    if ($artifacts->deleteFile($m->recording_path)) {
                        $m->forceFill(['recording_path' => null])->save();
                        $counts['recordings']++;
                    } else {
                        $counts['kept']++;
                    }
                });
            });

        // 2. Transcrições, eventos, participantes e o link da reunião.
        $endedBefore($finished(), $transcriptCutoff)
            ->where(fn ($q) => $q->whereNotNull('transcript_path')
                ->orWhereNotNull('join_url')
                ->orWhereNotNull('participants')
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('mida_meeting_events')
                    ->whereColumn('mida_meeting_events.meeting_id', 'mida_meetings.id')))
            ->eachById(function (MidaMeeting $m) use ($artifacts, $dry, &$counts) {
                MeetingLock::run($m->id, function () use ($m, $artifacts, $dry, &$counts) {
                    $m->refresh();
                    $events = MidaMeetingEvent::where('meeting_id', $m->id);
                    if ($dry) {
                        $counts['transcripts'] += $m->transcript_path ? 1 : 0;
                        $counts['events'] += $events->count();

                        return;
                    }
                    // Mark while holding the same mutex used by callbacks/copying;
                    // late callbacks cannot repopulate data once purge starts.
                    $m->forceFill(['data_purged_at' => now()])->save();
                    $counts['events'] += $events->delete();
                    // Os nomes dos participantes são da reunião como a transcrição.
                    $fill = ['join_url' => null, 'participants' => null];
                    if ($m->transcript_path) {
                        if ($artifacts->deleteFile($m->transcript_path)) {
                            $fill['transcript_path'] = null;
                            $counts['transcripts']++;
                        } else {
                            $counts['kept']++;
                        }
                    }
                    $m->forceFill($fill)->save();
                    $m->forceFill(['data_purged_at' => now()])->save();
                });
            });

        $this->info(sprintf(
            '%sGravações: %d · transcrições: %d · eventos: %d · ficheiros por apagar: %d',
            $dry ? '[simulação] ' : '',
            $counts['recordings'], $counts['transcripts'], $counts['events'], $counts['kept']
        ));

        return self::SUCCESS;
    }
}
