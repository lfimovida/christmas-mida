<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * LF-100512 — aplica um estado do worker a uma reunião. Um só caminho para o
 * callback `state` (MidaMeetCallbackController) e para a reconciliação do
 * mida-meetings:sync (GET /api/meetings/{uuid} quando os callbacks param).
 */
class MeetingState
{
    public const COUNTERS = ['recall_seconds', 'stt_seconds', 'tts_chars', 'llm_tokens'];

    /**
     * @return array{conflict: bool, just_finished: bool, status: string}
     */
    public static function apply(MidaMeeting $meeting, array $data): array
    {
        $result = DB::transaction(function () use ($meeting, $data) {
            /** @var MidaMeeting $locked */
            $locked = MidaMeeting::whereKey($meeting->id)->lockForUpdate()->first();
            $status = $data['status'];

            if (! $locked->canMoveTo($status)) {
                return ['conflict' => true, 'just_finished' => false, 'status' => $locked->status];
            }

            $wasFinished = $locked->isFinished();
            $fill = ['status' => $status, 'last_callback_at' => now()];

            if (is_string($data['bot_id'] ?? null) && $data['bot_id'] !== '') {
                $fill['bot_id'] = mb_substr($data['bot_id'], 0, 120);
            }
            if (is_array($data['usage'] ?? null)) {
                // Somado por sessão: uma recriação recomeça o usage a zero.
                $fill['usage'] = MidaMeeting::mergeUsage($locked->usage, self::usage($data['usage']));
            }
            if ($locked->status === MidaMeeting::STATUS_FAILED && $status !== MidaMeeting::STATUS_FAILED) {
                // Recriada pelo worker depois de falhar: sessão nova, a reunião
                // volta a estar em curso; a ata desta sessão também vai por email.
                $fill['ended_at'] = null;
                $fill['minutes_received_at'] = null;
                $fill['final_state_at'] = null;
                // A ata da sessão que falhou fica arquivada (sem prazo, como a
                // ata) e sai de `minutes`: a cópia/libertação esperam pela nova.
                if ($locked->minutes !== null) {
                    $fill['previous_minutes'] = trim(($locked->previous_minutes ? $locked->previous_minutes . "\n\n---\n\n" : '') . $locked->minutes);
                    $fill['minutes'] = null;
                }
            }
            foreach (['muted' => 'muted', 'suggestions' => 'suggestions_enabled'] as $in => $column) {
                if (is_bool($data[$in] ?? null)) {
                    $fill[$column] = $data[$in];
                }
            }
            if (is_array($data['participants'] ?? null)) {
                $fill['participants'] = self::participants($data['participants']);
            }
            if ($status === MidaMeeting::STATUS_LIVE && ! $locked->started_at) {
                $fill['started_at'] = self::date($data['started_at'] ?? null) ?? now();
            }
            if (in_array($status, [MidaMeeting::STATUS_ENDED, MidaMeeting::STATUS_FAILED], true)) {
                if (! $locked->ended_at) {
                    $fill['ended_at'] = self::date($data['ended_at'] ?? null) ?? now();
                }
                // Um estado final depois da ata é o último que o worker manda
                // (traz os tokens da ata): só a partir daí se liberta o worker.
                $fill['final_state_at'] = now();
                // Uma reunião acabada já não volta a ser criada.
                $fill['callback_token_pending'] = null;
            }

            $locked->forceFill($fill)->save();

            return ['conflict' => false, 'just_finished' => ! $wasFinished && $locked->isFinished(), 'status' => $locked->status];
        });

        if ($result['just_finished'] && $result['status'] === MidaMeeting::STATUS_FAILED
            && is_string($data['error'] ?? null) && $data['error'] !== '') {
            MidaMeetingEvent::create([
                'meeting_id' => $meeting->id,
                'at' => now(),
                'kind' => 'error',
                'text' => mb_substr($data['error'], 0, 2000),
            ]);
        }

        return $result;
    }

    /** Os campos de custo do contrato; `estimated` diz quais são estimativas. */
    public static function usage(array $usage): array
    {
        $out = [];
        foreach (self::COUNTERS as $key) {
            if (is_numeric($usage[$key] ?? null)) {
                $out[$key] = $usage[$key] + 0;
            }
        }
        if (is_string($usage['variant'] ?? null)) {
            $out['variant'] = mb_substr($usage['variant'], 0, 40);
        }
        if (is_scalar($usage['session'] ?? null) && (string) $usage['session'] !== '') {
            $out['session'] = mb_substr((string) $usage['session'], 0, 80);
        }
        $out['estimated'] = array_values(array_intersect(
            is_array($usage['estimated'] ?? null) ? $usage['estimated'] : [],
            self::COUNTERS
        ));

        return $out;
    }

    public static function participants(array $participants): array
    {
        $names = [];
        foreach (array_slice($participants, 0, 200) as $p) {
            $name = is_array($p) ? ($p['name'] ?? null) : $p;
            if (is_scalar($name) && trim((string) $name) !== '') {
                $names[] = mb_substr(trim((string) $name), 0, 120);
            }
        }

        return array_values(array_unique($names));
    }

    public static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            // Na zona da aplicação: o Eloquent grava a hora tal como vem, sem
            // converter, e um «Z» guardado como Lisboa ficava uma hora ao lado.
            return Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
