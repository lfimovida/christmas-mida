<?php

namespace App\Http\Controllers;

use App\Jobs\CopyMidaMeetingArtifacts;
use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Services\MidaMeet\MeetingLock;
use App\Services\MidaMeet\MeetingMinutes;
use App\Services\MidaMeet\MeetingState;
use App\Support\ReleaseClientEarly;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * LF-100512 — o worker das reuniões a chamar a plataforma de volta
 * (`POST /api/mida-meet/{uuid}/{events|state|minutes}`; o worker recebe o URL
 * BASE e acrescenta o resto).
 *
 * Sem sessão: cada pedido traz `Authorization: Bearer <callback_token>`, o
 * token aleatório que a plataforma deu a ESTA reunião (guardado só como
 * sha256). O token de uma reunião não abre outra (401).
 *
 * Entrega do worker (README do tools/mida-meet, PR #587): outbox por reunião,
 * um pedido de cada vez, repetido SEM FIM até 2xx/409; 410 descarta. Daí:
 *  - reunião que já não existe → 410 (e só nesse caso);
 *  - pedido repetido (mesmo `X-Mida-Meet-Delivery`) → 200 sem refazer nada;
 *  - eventos deduplicados por (reunião, seq) — a rede de segurança se a
 *    marca da entrega se perder;
 *  - validação tolerante: um campo a mais, um tipo de evento novo ou um texto
 *    longo não podem dar 422, porque um 4xx permanente bloqueia a fila dessa
 *    reunião para sempre.
 */
class MidaMeetCallbackController extends Controller
{
    /** Máximo de eventos por lote (o worker manda até 50). */
    public const MAX_BATCH = 1000;

    public const DELIVERY_HEADER = 'X-Mida-Meet-Delivery';

    /** Quanto tempo uma entrega fica marcada como recebida. */
    private const DELIVERY_TTL_DAYS = 14;

    /** POST …/events — {uuid, events: [{seq, at, kind, text, speaker?, confidence?, …}]}. */
    public function events(Request $request, string $uuid): JsonResponse
    {
        if ((int) $request->header('Content-Length', 0) > 4 * 1024 * 1024) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }
        $meeting = $this->meeting($request, $uuid);
        if ($duplicate = $this->duplicate($request, $meeting)) {
            return $duplicate;
        }

        $payload = $request->json()->all();
        if (! $this->generationMatches($meeting, $payload['generation'] ?? null)) {
            return response()->json(['error' => 'generation'], 409);
        }
        $events = array_is_list($payload) ? $payload : ($payload['events'] ?? null);
        if (! is_array($events) || count($events) > self::MAX_BATCH) {
            return response()->json(['error' => 'invalid', 'details' => 'events tem de ser uma lista (máx. '.self::MAX_BATCH.')'], 422);
        }

        $now = now();
        $rows = [];
        foreach ($events as $e) {
            if (! is_array($e)) {
                continue;
            }
            $at = MeetingState::date($e['at'] ?? null) ?? $now;
            $kind = is_string($e['kind'] ?? null) && in_array($e['kind'], MidaMeetingEvent::KINDS, true) ? $e['kind'] : 'state';
            $text = is_scalar($e['text'] ?? null) ? (string) $e['text'] : '';
            // Organizer declarations originate only in the authenticated platform form.
            // Legacy callbacks may omit seq, so seq=NULL alone cannot prove that origin.
            $structured = $kind === 'state' ? json_decode($text, true) : null;
            if (is_array($structured) && is_string($structured['type'] ?? null)
                && strtolower($structured['type']) === 'meeting_information') {
                continue;
            }
            // `decision` traz o tipo à parte (addressed, answer, proactive-skip…).
            if ($kind === 'decision' && is_string($e['decision'] ?? null) && $e['decision'] !== '') {
                $text = '['.mb_substr($e['decision'], 0, 40).'] '.$text;
            }
            $confidence = is_numeric($e['confidence'] ?? null) ? max(0, min(1, (float) $e['confidence'])) : null;

            $rows[] = [
                'meeting_id' => $meeting->id,
                'seq' => is_numeric($e['seq'] ?? null) && (int) $e['seq'] >= 0 ? (int) $e['seq'] : null,
                'at' => $at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s.v'),
                'kind' => $kind,
                'speaker' => is_scalar($e['speaker'] ?? null) && (string) $e['speaker'] !== '' ? mb_substr((string) $e['speaker'], 0, 120) : null,
                'text' => mb_substr($text, 0, 60000),
                'confidence' => $confidence === null ? null : round($confidence, 3),
                'created_at' => $now,
            ];
        }

        $stored = 0;
        $purged = false;
        MeetingLock::run($meeting->id, function () use ($rows, &$stored, &$purged, $meeting) {
            $current = MidaMeeting::whereKey($meeting->id)->first();
            if (! $current || $current->data_purged_at) {
                $purged = true;

                return;
            }
            foreach (array_chunk($rows, 100) as $chunk) {
                // (meeting_id, seq) é único: um lote repetido não duplica.
                $stored += MidaMeetingEvent::insertOrIgnore($chunk);
            }
        });
        if ($purged) {
            return response()->json(['error' => 'gone'], 410);
        }

        $meeting->forceFill(['last_callback_at' => now()])->saveQuietly();
        $this->markDelivered($request, $meeting);

        return response()->json(['ok' => true, 'stored' => $stored]);
    }

    /** POST …/state — {status, recall_status?, bot_id?, started_at?, ended_at?, muted?, suggestions?, participants?, usage?, error?}. */
    public function state(Request $request, string $uuid): JsonResponse
    {
        if ((int) $request->header('Content-Length', 0) > 4 * 1024 * 1024) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }
        $meeting = $this->meeting($request, $uuid);
        if ($duplicate = $this->duplicate($request, $meeting)) {
            return $duplicate;
        }

        $validator = Validator::make($request->json()->all(), [
            'status' => ['required', 'string', Rule::in([
                MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE,
                MidaMeeting::STATUS_ENDED, MidaMeeting::STATUS_FAILED,
            ])],
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'invalid', 'details' => $validator->errors()], 422);
        }
        $data = $request->json()->all();
        if (! $this->generationMatches($meeting, $data['generation'] ?? null)) {
            return response()->json(['error' => 'generation'], 409);
        }

        $result = MeetingState::apply($meeting, $data);

        // 409 conta como entregue para o worker: um estado atrasado não reabre
        // uma reunião terminada, e não fica a ser repetido.
        if ($result['conflict']) {
            $this->markDelivered($request, $meeting);

            return response()->json(['error' => 'transition', 'status' => $result['status']], 409);
        }

        if ($result['just_finished'] && $result['status'] === MidaMeeting::STATUS_ENDED) {
            $this->copyArtifactsLater($meeting->id);
        }

        $this->markDelivered($request, $meeting);

        return response()->json(['ok' => true, 'status' => $result['status']]);
    }

    /** POST …/minutes — {transcript_ready, minutes_text, decisions[], tasks[{text, owner, due}|string], …}. */
    public function minutes(Request $request, string $uuid): JsonResponse
    {
        if ((int) $request->header('Content-Length', 0) > 4 * 1024 * 1024) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }
        $meeting = $this->meeting($request, $uuid);
        if ($duplicate = $this->duplicate($request, $meeting)) {
            return $duplicate;
        }

        $data = $request->json()->all();
        if (! $this->generationMatches($meeting, $data['generation'] ?? null)) {
            return response()->json(['error' => 'generation'], 409);
        }
        if (! is_string($data['minutes_text'] ?? null) || trim($data['minutes_text']) === '') {
            return response()->json(['error' => 'invalid', 'details' => 'minutes_text em falta'], 422);
        }

        $text = self::composeMinutes(
            $data['minutes_text'],
            is_array($data['decisions'] ?? null) ? $data['decisions'] : [],
            is_array($data['tasks'] ?? null) ? $data['tasks'] : [],
        );

        // Um email por ata, mesmo que o pedido se repita com outra entrega.
        $usage = is_array($data['usage'] ?? null) ? MeetingState::usage($data['usage']) : null;
        if (is_array($usage) && isset($usage['session']) && $usage['session'] !== $meeting->generation) {
            return response()->json(['error' => 'generation'], 409);
        }
        if ($usage !== null) {
            $usage['session'] ??= $meeting->generation;
        }
        $stored = MeetingMinutes::store($meeting, $text, (string) $data['generation'], $usage);
        if (($stored['reason'] ?? null) === 'generation') {
            return response()->json(['error' => 'generation'], 409);
        }
        if (($stored['reason'] ?? null) === 'empty') {
            return response()->json(['error' => 'invalid'], 422);
        }
        $first = (bool) ($stored['stored'] ?? false);

        $meeting->refresh();

        if ($first) {
            MeetingMinutes::retryNotification($meeting);
        }

        if ($meeting->status === MidaMeeting::STATUS_ENDED) {
            $this->copyArtifactsLater($meeting->id);
        }

        $this->markDelivered($request, $meeting);

        return response()->json(['ok' => true, 'emailed' => $first]);
    }

    /**
     * A ata guardada: o texto do worker e, por baixo, as decisões e tarefas que
     * o texto ainda não tem (a ata em markdown do worker costuma já as trazer).
     */
    public static function composeMinutes(string $minutes, array $decisions, array $tasks): string
    {
        $text = trim($minutes);
        $line = function ($item, bool $task): string {
            if (is_array($item)) {
                $parts = [trim((string) ($item['text'] ?? ''))];
                if ($task) {
                    $parts[] = 'Responsável: '.(trim((string) ($item['owner'] ?? '')) ?: 'Por definir');
                    $parts[] = 'Prazo: '.(trim((string) ($item['due'] ?? '')) ?: 'Por definir');
                }

                return $parts[0] === '' ? '' : implode(' — ', $parts);
            }

            $value = is_scalar($item) ? trim((string) $item) : '';

            return $value !== '' && $task ? $value.' — Responsável: Por definir — Prazo: Por definir' : $value;
        };

        foreach (['Decisões' => $decisions, 'Tarefas' => $tasks] as $heading => $items) {
            preg_match('/(?:^|\n)\h*#{0,6}\h*'.preg_quote($heading, '/').'\h*\R(.*?)(?=\R\h*#{1,6}\h|\z)/su', $text, $section);
            $existing = $section[1] ?? '';
            $items = array_values(array_unique(array_filter(array_map(fn ($item) => $line($item, $heading === 'Tarefas'), $items), function (string $i) use ($existing) {
                $description = preg_quote(explode(' — ', $i)[0], '/');

                return $i !== '' && ! preg_match('/^\h*[-*]\h+'.$description.'(?:\h*—|\h*$)/mu', $existing);
            })));
            if ($items !== []) {
                $text .= "\n\n## {$heading}\n".implode("\n", array_map(fn ($i) => "- {$i}", $items));
            }
        }

        return $text;
    }

    /** Já recebido (mesmo X-Mida-Meet-Delivery)? Responde 200 sem refazer nada. */
    private function duplicate(Request $request, MidaMeeting $meeting): ?JsonResponse
    {
        $key = $this->deliveryKey($request, $meeting);

        return $key !== null && Cache::has($key)
            ? response()->json(['ok' => true, 'duplicate' => true])
            : null;
    }

    private function markDelivered(Request $request, MidaMeeting $meeting): void
    {
        if ($key = $this->deliveryKey($request, $meeting)) {
            Cache::put($key, true, now()->addDays(self::DELIVERY_TTL_DAYS));
        }
    }

    private function deliveryKey(Request $request, MidaMeeting $meeting): ?string
    {
        $id = (string) $request->header(self::DELIVERY_HEADER, '');
        if ($id === '' || strlen($id) > 200) {
            return null;
        }

        // Por reunião e por endpoint: o id de uma reunião não silencia outra.
        return 'mida-meet:delivery:'.$meeting->id.':'.$request->route()->getActionMethod().':'.sha1($id);
    }

    /**
     * A cópia (pode ser um mp4 de 1 h) corre depois de a resposta sair: o
     * Apache mod_php não liberta o cliente com defer() (ReleaseClientEarly).
     */
    private function copyArtifactsLater(int $meetingId): void
    {
        ReleaseClientEarly::afterResponse(function () use ($meetingId) {
            try {
                CopyMidaMeetingArtifacts::dispatch($meetingId);
            } catch (\Throwable $e) {
                Log::warning("Reunião da Mida #{$meetingId}: cópia dos artefactos não agendada — {$e->getMessage()}");
            }
        });
    }

    private function meeting(Request $request, string $uuid): MidaMeeting
    {
        $raw = $request->getContent();
        if (strlen($raw) > 4 * 1024 * 1024) {
            abort(response()->json(['error' => 'payload_too_large'], 413));
        }
        $meeting = MidaMeeting::where('uuid', $uuid)->first();

        // 410 só quando a reunião já não existe: o worker descarta o envio.
        if (! $meeting) {
            abort(response()->json(['error' => 'gone'], 410));
        }
        if ($meeting->data_purged_at !== null) {
            abort(response()->json(['error' => 'gone'], 410));
        }
        if (! $meeting->callbackTokenMatches($request->bearerToken())) {
            abort(response()->json(['error' => 'unauthorized'], 401));
        }

        return $meeting;
    }

    private function generationMatches(MidaMeeting $meeting, mixed $generation): bool
    {
        // Legacy rows have no generation and are fail-closed until explicitly
        // migrated; modern callbacks must carry the UUID at the top level.
        return is_string($meeting->generation) && Str::isUuid($meeting->generation)
            && is_string($generation) && hash_equals($meeting->generation, $generation);
    }
}
