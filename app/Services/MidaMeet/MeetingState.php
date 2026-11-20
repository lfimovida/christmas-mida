<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use Illuminate\Support\Carbon;
use App\Services\MidaMeet\Finance\MeetingFinance;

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
        $mutex = MeetingLock::acquire($meeting->id);
        try {
            $locked = MidaMeeting::whereKey($meeting->id)->first();
            if (! $locked || $locked->data_purged_at || ! isset($data['generation']) || ! hash_equals((string) $locked->generation, (string) $data['generation'])) {
                return ['conflict' => true, 'just_finished' => false, 'status' => $locked?->status ?? MidaMeeting::STATUS_FAILED];
            }
            $status = $data['status'];
            if ($locked->bot_id && ! empty($data['bot_id']) && ! hash_equals((string) $locked->bot_id, (string) $data['bot_id'])) {
                return ['conflict' => true, 'just_finished' => false, 'status' => $locked->status];
            }

            if (! $locked->canMoveTo($status)) {
                return ['conflict' => true, 'just_finished' => false, 'status' => $locked->status];
            }

            $wasFinished = $locked->isFinished();
            $fill = ['status' => $status, 'last_callback_at' => now()];
            if (array_key_exists('capture', $data)) {
                MeetingCapture::apply($locked, $data['capture']);
            }

            if (is_string($data['bot_id'] ?? null) && $data['bot_id'] !== '') {
                $fill['bot_id'] = mb_substr($data['bot_id'], 0, 120);
                $fill['creation_requires_reconciliation'] = false;
                $fill['callback_token_pending'] = null;
            }
            if (is_array($data['usage'] ?? null)) {
                // Somado por sessão: uma recriação recomeça o usage a zero.
                $usage = self::usage($data['usage']);
                if (isset($usage['session']) && $usage['session'] !== $locked->generation) {
                    return ['conflict' => true, 'just_finished' => false, 'status' => $locked->status];
                }
                $usage['session'] ??= $locked->generation;
                $fill['usage'] = MidaMeeting::mergeUsage($locked->usage, $usage);
            }
            if ($locked->status === MidaMeeting::STATUS_FAILED && $status !== MidaMeeting::STATUS_FAILED) {
                if (($data['generation'] ?? null) === $locked->generation) {
                    return ['conflict' => true, 'just_finished' => false, 'status' => $locked->status];
                }
                // Recriada pelo worker depois de falhar: sessão nova, a reunião
                // volta a estar em curso; a ata desta sessão também vai por email.
                $fill['ended_at'] = null;
                $fill['minutes_received_at'] = null;
                $fill['final_state_at'] = null;
                // A ata da sessão que falhou fica arquivada (sem prazo, como a
                // ata) e sai de `minutes`: a cópia/libertação esperam pela nova.
                if ($locked->minutes !== null) {
                    $fill['previous_minutes'] = trim(($locked->previous_minutes ? $locked->previous_minutes."\n\n---\n\n" : '').$locked->minutes);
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

            $result = ['conflict' => false, 'just_finished' => ! $wasFinished && $locked->isFinished(), 'status' => $locked->status];
            if ($result['just_finished'] && $result['status'] === MidaMeeting::STATUS_FAILED
                && is_string($data['error'] ?? null) && $data['error'] !== '' && ! $locked->data_purged_at) {
                MidaMeetingEvent::create(['meeting_id' => $locked->id, 'at' => now(), 'kind' => 'error', 'text' => mb_substr($data['error'], 0, 2000)]);
            }
        } finally {
            $mutex->release();
        }

        MeetingFinance::captureSafely($meeting);

        return $result;
    }

    /** Os campos de custo do contrato; `estimated` diz quais são estimativas. */
    public static function usage(array $usage): array
    {
        $out = [];
        $missing = [];
        foreach (self::COUNTERS as $key) {
            if (is_numeric($usage[$key] ?? null) && is_finite((float) $usage[$key]) && (float) $usage[$key] >= 0) {
                $out[$key] = $usage[$key] + 0;
            } elseif (array_key_exists($key, $usage) || isset($usage['schema_version'])) {
                $missing[] = $key;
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

        foreach (['revision', 'schema_version'] as $key) {
            if (is_int($usage[$key] ?? null) && $usage[$key] >= 0) {
                $out[$key] = $usage[$key];
            }
        }
        if (is_bool($usage['incomplete'] ?? null)) {
            $out['incomplete'] = $usage['incomplete'];
        }
        $unknown = [...$missing, ...array_values(array_intersect(array_filter((array) ($usage['unknown'] ?? []), 'is_string'),
            [...self::COUNTERS, 'input_tokens', 'output_tokens', 'operations', 'persistence', 'pending_request', 'legacy_snapshot', 'counter_decreased']))];
        if ($unknown !== []) {
            $out['unknown'] = array_values(array_unique($unknown));
            $out['incomplete'] = true;
        }
        if (is_array($usage['operations'] ?? null)) {
            if (count($usage['operations']) > 100) {
                $out['incomplete'] = true;
                $out['unknown'] = array_values(array_unique([...(array) ($out['unknown'] ?? []), 'operations']));
            }
            $out['operations'] = [];
            foreach (array_slice($usage['operations'], 0, 100, true) as $key => $operation) {
                if (! is_array($operation) || ! is_string($key) || ! preg_match('/^[a-zA-Z0-9_.:-]{1,160}$/D', $key)) {
                    continue;
                }
                $clean = [];
                foreach (['calls', 'input_tokens', 'output_tokens', 'total_tokens', 'chars', 'seconds'] as $field) {
                    if (is_numeric($operation[$field] ?? null) && is_finite((float) $operation[$field]) && (float) $operation[$field] >= 0) {
                        $clean[$field] = $operation[$field] + 0;
                    }
                }
                foreach (['provider', 'service', 'model', 'deployment', 'operation', 'unit'] as $field) {
                    if (is_string($operation[$field] ?? null)) {
                        $clean[$field] = mb_substr($operation[$field], 0, 160);
                    }
                }
                foreach (['estimated', 'incomplete'] as $field) {
                    if (is_bool($operation[$field] ?? null)) {
                        $clean[$field] = $operation[$field];
                    }
                }
                foreach (['at', 'from', 'until'] as $field) {
                    if (isset($operation[$field])) {
                        try {
                            $clean[$field] = \App\Services\MidaMeet\Finance\Tariff::date($operation[$field])->format('Y-m-d\TH:i:s.u\Z');
                        } catch (\Throwable) {
                            $clean['incomplete'] = true;
                        }
                    }
                }
                if (is_string($operation['currency'] ?? null) && preg_match('/^[A-Z]{3}$/D', $operation['currency'])) {
                    $clean['currency'] = $operation['currency'];
                }
                $out['operations'][$key] = $clean;
            }
        }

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
            $date = Carbon::parse($value)->setTimezone(config('app.timezone'));
            // LF-100703 — 1000-01-01Z em Lisboa (LMT -00:36:45) é 0999-12-31, fora do DATETIME:
            // só anos 1001-9998 depois de converter (o worker aplica o mesmo intervalo).
            return $date->year >= 1001 && $date->year <= 9998 ? $date : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
