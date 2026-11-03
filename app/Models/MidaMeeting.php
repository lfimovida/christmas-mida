<?php

namespace App\Models;

use App\Services\MidaMeet\MeetingLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * LF-100512 — uma reunião a que a Mida foi enviada. Uma linha por reunião:
 * estado, silenciar, sugestões, custos e ata são desta reunião e de mais
 * nenhuma (várias Midas em simultâneo).
 *
 * @property string $uuid
 * @property string $status
 */
class MidaMeeting extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $meeting): void {
            $meeting->generation ??= (string) Str::uuid();
        });
        static::deleting(function (self $meeting): void {
            \App\Models\MidaMeetingQuote::where('meeting_id', $meeting->id)->delete();
            $meeting->forceFill(['data_purged_at' => now()])->saveQuietly();
            // MyISAM does not cascade; never leave event rows behind.
            $meeting->events()->delete();
            $meeting->eraseAssistantConversation();
            foreach (['recording_path', 'transcript_path'] as $field) {
                $path = $meeting->{$field};
                if ($path !== null && str_starts_with($path, $meeting->storageDir().'/') && ! str_contains($path, '..') && ! Storage::disk('local')->delete($path) && Storage::disk('local')->exists($path)) {
                    throw new \RuntimeException('meeting artifact cleanup failed');
                }
            }
            foreach ((array) $meeting->artifact_receipts as $receipt) {
                $path = is_array($receipt) ? ($receipt['path'] ?? null) : null;
                if (is_string($path) && str_starts_with($path, $meeting->storageDir().'/') && ! str_contains($path, '..') && ! Storage::disk('local')->delete($path) && Storage::disk('local')->exists($path)) {
                    throw new \RuntimeException('meeting artifact cleanup failed');
                }
            }
        });
    }

    /**
     * LF-100582 B1 (revisão do Francisco ao #800): a conversa da Mida desta
     * reunião guarda tudo o que lhe disseram na sala, de qualquer orador, e as
     * respostas. É dado da reunião como a transcrição: sai com ela aos 90 dias
     * (mida-meetings:purge) e quando a reunião é apagada à mão. Pelo apagamento
     * normal da conversa (mensagens, fragmentos, ligações a processos, ações de
     * escrita: tudo explícito, o dev é MyISAM), sem a quarentena de memórias de
     * todo o dono: um turno de reunião nunca lê nem escreve memória.
     */
    public function eraseAssistantConversation(): void
    {
        if ($this->assistant_conversation_id === null) {
            return;
        }
        $conversation = MidaConversation::find($this->assistant_conversation_id);
        if ($conversation) {
            app(\App\Services\Mida\MidaFragmentStore::class)->deleteConversation($conversation, purgeOwnerQuarantine: false);
        }
        $this->forceFill(['assistant_conversation_id' => null, 'assistant_pending_action_id' => null,
            'assistant_pending_expires_at' => null, 'assistant_pending_bound_ms' => null])->saveQuietly();
    }

    public function delete(): ?bool
    {
        if (! $this->exists) {
            return null;
        }

        return MeetingLock::run($this->id, fn () => parent::delete());
    }

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_JOINING = 'joining';

    public const STATUS_LIVE = 'live';

    public const STATUS_ENDED = 'ended';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_SCHEDULED => 'Agendada',
        self::STATUS_JOINING => 'A entrar',
        self::STATUS_LIVE => 'A decorrer',
        self::STATUS_ENDED => 'Terminada',
        self::STATUS_FAILED => 'Falhou',
    ];

    /**
     * Para onde cada estado pode ir. Um callback que mande a reunião para trás
     * (um `live` atrasado depois do `ended`) é recusado: `ended` não se reabre.
     * `failed` reabre para `joining`/`live`: o worker recria a reunião com o
     * mesmo uuid depois de uma falha, numa sessão nova (a entrega do worker é
     * por ordem, por isso um `joining` depois de `failed` é essa sessão nova).
     */
    public const TRANSITIONS = [
        self::STATUS_SCHEDULED => [self::STATUS_JOINING, self::STATUS_LIVE, self::STATUS_ENDED, self::STATUS_FAILED],
        self::STATUS_JOINING => [self::STATUS_LIVE, self::STATUS_ENDED, self::STATUS_FAILED],
        self::STATUS_LIVE => [self::STATUS_ENDED, self::STATUS_FAILED],
        self::STATUS_ENDED => [],
        self::STATUS_FAILED => [self::STATUS_JOINING, self::STATUS_LIVE],
    ];

    public const USAGE_COUNTERS = ['recall_seconds', 'stt_seconds', 'tts_chars', 'llm_tokens'];

    public const PLATFORMS = [
        'zoom' => 'Zoom',
        'meet' => 'Google Meet',
        'teams' => 'Microsoft Teams',
    ];

    /** Anfitriões aceites por plataforma: a Mida só entra em links destas. */
    public const PLATFORM_HOSTS = [
        'zoom' => ['zoom.us', 'zoom.com'],
        'meet' => ['meet.google.com'],
        'teams' => ['teams.microsoft.com', 'teams.live.com'],
    ];

    /** Variante do bot da Recall (contrato do card). */
    public const VARIANTS = [
        'web_gpu' => 'Avatar 3D',
        'web_4_core' => 'Retrato 2D',
    ];

    public const ARTIFACTS = ['recording', 'transcript', 'minutes'];

    protected $fillable = [
        'uuid', 'generation', 'title', 'platform', 'join_url', 'status', 'variant', 'requested_by',
        'bot_id', 'callback_token_hash', 'callback_token_pending', 'started_at', 'ended_at', 'muted',
        'suggestions_enabled', 'participants', 'usage', 'artifact_receipts', 'minutes', 'minutes_received_at',
        'transcript_path', 'recording_path', 'worker_released_at', 'final_state_at', 'last_callback_at', 'previous_minutes', 'data_purged_at', 'notification_attempts', 'notification_last_attempt_at', 'notification_sent_at', 'notification_last_error', 'creation_requires_reconciliation',
    ];

    protected $hidden = ['join_url', 'callback_token_hash', 'callback_token_pending'];

    protected function casts(): array
    {
        return [
            'join_url' => 'encrypted',
            'generation' => 'string',
            'callback_token_pending' => 'encrypted',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'minutes_received_at' => 'datetime',
            'worker_released_at' => 'datetime',
            'final_state_at' => 'datetime',
            'last_callback_at' => 'datetime',
            'muted' => 'boolean',
            'suggestions_enabled' => 'boolean',
            'participants' => 'array',
            'usage' => 'array',
            'artifact_receipts' => 'array',
            'data_purged_at' => 'datetime',
            'notification_attempts' => 'integer',
            'notification_last_attempt_at' => 'datetime',
            'notification_sent_at' => 'datetime',
            'creation_requires_reconciliation' => 'boolean',
            'organizer_authority_by' => 'integer',
            'organizer_authority_at' => 'datetime',
            'organizer_authority_revoked_at' => 'datetime',
            'assistant_conversation_id' => 'integer',
            'assistant_pending_action_id' => 'integer',
            'assistant_pending_expires_at' => 'datetime',
            'assistant_pending_bound_ms' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MidaMeetingEvent::class, 'meeting_id');
    }

    /**
     * Um token novo (32 bytes aleatórios): guarda o hash e, cifrado, o texto
     * até o worker confirmar a criação (ver a migração).
     */
    public function issueCallbackToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->callback_token_hash = hash('sha256', $token);
        $this->callback_token_pending = $token;

        return $token;
    }

    public function callbackTokenMatches(?string $token): bool
    {
        return is_string($token) && $token !== ''
            && is_string($this->callback_token_hash)
            && hash_equals($this->callback_token_hash, hash('sha256', $token));
    }

    public function canMoveTo(string $status): bool
    {
        return $status === $this->status
            || in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /**
     * Junta o `usage` recebido ao que já está guardado, por sessão do worker.
     *
     * O worker manda sempre o acumulado DA SESSÃO; uma recriação (mesmo uuid
     * depois de `failed`) começa uma sessão nova a zero. Guarda-se o último
     * valor de cada sessão (`sessions`) e os totais são a soma. A sessão vem em
     * `usage.session` é a geração durável. Uma descida não cria uma sessão:
     * pode ser entrega fora de ordem ou medição incompleta após restart.
     *
     * @param  array<string, mixed>  $incoming  já filtrado (números, variant, estimated, session?)
     * @return array<string, mixed>
     */
    public static function mergeUsage(?array $stored, array $incoming): array
    {
        $sessions = array_values(array_filter((array) ($stored['sessions'] ?? []), 'is_array'));
        $entry = array_intersect_key($incoming, array_flip([...self::USAGE_COUNTERS, 'session', 'variant', 'revision', 'schema_version', 'incomplete', 'unknown', 'estimated', 'operations']));
        $session = array_key_exists('session', $entry) ? (string) $entry['session'] : '__legacy';
        $index = null;
        foreach ($sessions as $i => $saved) {
            if ((string) ($saved['session'] ?? '__legacy') === $session) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            $sessions[] = $entry;
            $index = count($sessions) - 1;
        } else {
            $previousRevision = $sessions[$index]['revision'] ?? null;
            $older = isset($entry['revision'], $sessions[$index]['revision']) && $entry['revision'] < $sessions[$index]['revision'];
            foreach (self::USAGE_COUNTERS as $key) {
                if (! $older && (isset($sessions[$index][$key]) || isset($entry[$key]))) {
                    $old = $sessions[$index][$key] ?? 0;
                    $new = $entry[$key] ?? 0;
                    if (isset($entry['revision'], $sessions[$index]['revision'], $entry[$key])
                        && $entry['revision'] > $sessions[$index]['revision'] && $new < $old) {
                        $entry['incomplete'] = true;
                        $entry['unknown'] = array_unique([...(array) ($entry['unknown'] ?? []), 'counter_decreased']);
                    }
                    $value = max($old + 0, $new + 0);
                    $sessions[$index][$key] = is_int($old) && is_int($new) ? (int) $value : $value;
                }
            }
            foreach (['session', 'variant', 'revision', 'schema_version'] as $key) {
                if (! $older && array_key_exists($key, $entry)) {
                    $sessions[$index][$key] = $entry[$key];
                }
            }
            if (! $older) {
                foreach ((array) ($entry['operations'] ?? []) as $key => $operation) {
                    $saved = $sessions[$index]['operations'][$key] ?? [];
                    foreach (['calls', 'input_tokens', 'output_tokens', 'total_tokens', 'chars', 'seconds'] as $field) {
                        if (isset($operation[$field])) {
                            if (isset($saved[$field], $entry['revision'], $previousRevision)
                                && $entry['revision'] > $previousRevision && $operation[$field] < $saved[$field]) {
                                $saved['incomplete'] = true;
                                $entry['incomplete'] = true;
                                $entry['unknown'][] = 'counter_decreased';
                            }
                            $saved[$field] = max($saved[$field] ?? 0, $operation[$field]);
                        }
                    }
                    foreach (['provider', 'service', 'model', 'deployment', 'operation', 'unit', 'currency', 'at', 'from'] as $field) {
                        if (isset($operation[$field])) {
                            if (isset($saved[$field]) && $saved[$field] !== $operation[$field]) {
                                $saved['incomplete'] = true;
                                $entry['incomplete'] = true;
                            } else {
                                $saved[$field] = $operation[$field];
                            }
                        }
                    }
                    if (isset($operation['until'])) {
                        $saved['until'] = isset($saved['until']) && $saved['until'] > $operation['until'] ? $saved['until'] : $operation['until'];
                    }
                    foreach (['incomplete', 'estimated'] as $field) {
                        if (array_key_exists($field, $operation) || array_key_exists($field, $saved)) {
                            $saved[$field] = ($saved[$field] ?? false) || ($operation[$field] ?? false);
                        }
                    }
                    $sessions[$index]['operations'][$key] = $saved;
                }
            }
            if (array_key_exists('incomplete', $entry)) {
                $sessions[$index]['incomplete'] = ($sessions[$index]['incomplete'] ?? false) || $entry['incomplete'];
            }
            if (isset($entry['unknown'])) {
                $sessions[$index]['unknown'] = array_values(array_unique([...(array) ($sessions[$index]['unknown'] ?? []), ...$entry['unknown']]));
            }
            if (isset($entry['estimated'])) {
                $sessions[$index]['estimated'] = array_values(array_unique([...(array) ($sessions[$index]['estimated'] ?? []), ...$entry['estimated']]));
            }
        }

        $out = [];
        foreach (self::USAGE_COUNTERS as $key) {
            $values = array_filter(array_column($sessions, $key), 'is_numeric');
            if ($values !== []) {
                $out[$key] = array_sum($values);
            }
        }
        if (isset($incoming['variant'])) {
            $out['variant'] = $incoming['variant'];
        }
        $out['estimated'] = array_values(array_unique([...(array) ($stored['estimated'] ?? []), ...(array) ($incoming['estimated'] ?? ['recall_seconds']), ...array_merge([], ...array_map(fn ($s) => (array) ($s['estimated'] ?? []), $sessions))]));
        if (isset($incoming['schema_version']) || array_key_exists('incomplete', $incoming) || array_key_exists('incomplete', $stored ?? [])) {
            $out['incomplete'] = ($stored['incomplete'] ?? false) || in_array(true, array_column($sessions, 'incomplete'), true);
            $out['unknown'] = array_values(array_unique(array_merge((array) ($stored['unknown'] ?? []), ...array_map(fn ($s) => (array) ($s['unknown'] ?? []), $sessions))));
            if ($session !== '__legacy' && in_array('__legacy', array_map(fn ($s) => $s['session'] ?? '__legacy', $sessions), true)) {
                $out['incomplete'] = true;
                $out['unknown'][] = 'legacy_snapshot';
            }
        }
        if (isset($incoming['schema_version'])) {
            $out['schema_version'] = $incoming['schema_version'];
        }
        $out['sessions'] = $sessions;

        return $out;
    }

    /** Folga depois da ata para o último `state` do worker chegar. */
    public const RELEASE_GRACE_MINUTES = 10;

    /**
     * Pode a plataforma mandar o worker apagar a reunião? Só com a ata recebida
     * e depois do último `state` do worker (que traz os tokens da ata): um
     * estado final posterior à ata, ou RELEASE_GRACE_MINUTES sem ele.
     * (Os ficheiros copiados verifica-os MeetingArtifacts::copyFromWorker.)
     */
    public function workerReleasable(): bool
    {
        if ($this->status !== self::STATUS_ENDED || $this->minutes_received_at === null) {
            return false;
        }

        return ($this->final_state_at !== null && $this->final_state_at->gt($this->minutes_received_at))
            || $this->minutes_received_at->lte(now()->subMinutes(self::RELEASE_GRACE_MINUTES));
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_ENDED, self::STATUS_FAILED], true);
    }

    /** A pasta da reunião no disco `local`. */
    public function storageDir(): string
    {
        return 'mida-meetings/'.$this->uuid;
    }
}
