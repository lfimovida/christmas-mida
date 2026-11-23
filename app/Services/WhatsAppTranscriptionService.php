<?php

namespace App\Services;

use App\Models\ProposalRgpdConsent;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Speech\SpeechTranscriber;
use App\Services\Speech\SpeechTranscriptionException;
use App\Support\ProcessManagementAccess;
use App\Support\ReleaseClientEarly;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/** A pedido: POST reserva, afterResponse trabalha, GET apenas lê. */
class WhatsAppTranscriptionService
{
    public const LOCK_PREFIX = 'whatsapp.transcribe.';

    public const RETRY_SECONDS = 60;

    private const IDENTITY = ['proposal_id', 'account_holder_id', 'media_path', 'media_mime', 'media_sha256', 'media_size'];

    public function __construct(private readonly SpeechTranscriber $speech) {}

    public static function leaseSeconds(): int
    {
        return max(5, (int) config('services.mida.speech.stt.timeout', 60)) + 120;
    }

    public static function isVoiceNote(WhatsAppMessage $m): bool
    {
        return $m->media_type === 'audio' && $m->media_status === WhatsAppMediaService::STATUS_STORED;
    }

    public static function state(#[SensitiveParameter] WhatsAppMessage $m): string
    {
        if (in_array($m->transcription_status, ['pending', 'processing'], true)) {
            return $m->transcription_started_at?->gt(now()->subSeconds(self::leaseSeconds())) ? 'pending' : 'failed';
        }
        if ($m->transcribed_at !== null && $m->transcription !== null) {
            return 'completed';
        }

        return $m->transcription_status === 'failed' ? 'failed' : 'idle';
    }

    private static function payload(#[SensitiveParameter] WhatsAppMessage $m, bool $cached = true): array
    {
        $state = self::state($m);

        return [
            'status' => $state, 'attempt' => $m->transcription_attempt,
            'transcription' => $state === 'completed' ? (string) $m->transcription : null,
            'transcribed_at' => $state === 'completed' ? $m->transcribed_at?->format('d-m-Y H:i') : null,
            'no_speech' => $state === 'completed' && $m->transcription === '',
            'cached' => $cached,
            'message' => $state === 'failed' ? (SpeechTranscriptionException::MESSAGES[$m->transcription_error ?? 'timeout'] ?? SpeechTranscriptionException::MESSAGES['unavailable']) : null,
        ];
    }

    public function authorizeAndStatus(User $user, int $proposalId, int $messageId): array
    {
        [$m] = $this->current($user, $proposalId, $messageId);

        return self::payload($m);
    }

    public function authorizeAndStart(User $user, int $proposalId, int $messageId, bool $retry = false): array
    {
        [$m] = $this->current($user, $proposalId, $messageId);
        if ($this->reuse($m, $retry)) {
            return self::payload($m);
        }
        if (! $this->speech->configured()) {
            throw new TranscriptionRefused(SpeechTranscriptionException::MESSAGES['not_configured'], 503);
        }
        $lock = Cache::lock(self::LOCK_PREFIX.$messageId, self::leaseSeconds());
        if (! $lock->get()) {
            [$m] = $this->current($user, $proposalId, $messageId);
            if (self::state($m) === 'pending') {
                return self::payload($m);
            }
            throw new TranscriptionRefused('Esta mensagem já está a ser reservada. Aguarda um momento.', 409);
        }
        $scheduled = false;
        try {
            [$m, $consents] = $this->current($user, $proposalId, $messageId);
            if ($this->reuse($m, $retry)) {
                return self::payload($m);
            }
            $attempt = (string) Str::uuid();
            $snapshot = $m->only(self::IDENTITY) + ['id' => $m->id, 'consents' => $consents];
            $changes = [
                'transcription_status' => 'pending', 'transcription_attempt' => $attempt,
                'transcription_started_at' => now(), 'transcription_error' => null,
                'transcription' => null, 'transcribed_at' => null, 'updated_at' => now(),
            ];
            $claimed = $this->guardedRow($snapshot)
                ->where('transcription_attempt', $m->transcription_attempt)
                ->where('transcription_status', $m->transcription_status)->update($changes);
            if (! $claimed) {
                throw new TranscriptionRefused('A mensagem mudou entretanto. Atualiza a conversa.', 409);
            }
            ReleaseClientEarly::afterResponse(fn () => $this->run($user->id, $snapshot, $attempt, $lock->owner()));
            $scheduled = true;

            return self::payload($m->forceFill($changes), false);
        } finally {
            if (! $scheduled) {
                $lock->release();
            }
        }
    }

    private function reuse(#[SensitiveParameter] WhatsAppMessage $m, bool $retry): bool
    {
        $state = self::state($m);
        if ($state === 'pending' || ($state === 'completed' && ($m->transcription !== '' || ! $retry))
            || ($state === 'failed' && ! $retry)) {
            return true;
        }
        if (($state === 'failed' || $state === 'completed') && $retry
            && ($m->transcription_started_at ?? $m->transcribed_at)?->gt(now()->subSeconds(self::RETRY_SECONDS))) {
            throw new TranscriptionRefused('Já tentaste há instantes. Aguarda um minuto antes de tentar de novo.', 429);
        }

        return false;
    }

    /** Não serializa jobs com áudio, texto ou credenciais. */
    public function run(int $userId, #[SensitiveParameter] array $snapshot, string $attempt, #[SensitiveParameter] string $owner): void
    {
        $lock = Cache::restoreLock(self::LOCK_PREFIX.$snapshot['id'], $owner);
        $claimed = false;
        try {
            // LF-101067: through the single owner of the time limit (LF-100685): the
            // same limit in a web request, no CPU clock left running in CLI/tests.
            \App\Support\ExecutionTime::extend(self::leaseSeconds());
            $user = User::find($userId);
            if (! $user) {
                throw new TranscriptionRefused('Recurso indisponível.', 404);
            }
            [$m, $consents] = $this->current($user, (int) $snapshot['proposal_id'], $snapshot['id']);
            if ($m->only(self::IDENTITY) !== array_intersect_key($snapshot, array_flip(self::IDENTITY))
                || $consents !== $snapshot['consents'] || ! $lock->isOwnedByCurrentProcess()) {
                throw new TranscriptionRefused('A mensagem mudou entretanto.', 409);
            }
            // Uma callback repetida/reentrante não volta a chamar o provider.
            $claimed = (bool) $this->guardedRow($snapshot)->where('transcription_attempt', $attempt)
                ->where('transcription_status', 'pending')
                ->where('transcription_started_at', '>', now()->subSeconds(self::leaseSeconds()))
                ->update(['transcription_status' => 'processing']);
            if (! $claimed) {
                return;
            }
            $path = Storage::disk(DocumentStorageService::DISK)->path($m->media_path);
            if (WhatsAppMediaService::inspectFile($path, $m->media_mime) !== null) {
                throw new SpeechTranscriptionException('bad_audio');
            }
            [$fresh, $consents] = $this->current($user, (int) $snapshot['proposal_id'], $snapshot['id']);
            if ($fresh->only(self::IDENTITY) !== $m->only(self::IDENTITY) || $consents !== $snapshot['consents']) {
                throw new TranscriptionRefused('A mensagem mudou entretanto.', 409);
            }
            $noSpeech = null;
            try {
                $result = $this->speech->transcribe($path, $m->media_mime, $m->media_sha256);
                $text = $result->text;
            } catch (SpeechTranscriptionException $e) {
                if (! in_array($e->reason, ['no_speech', 'empty'], true)) {
                    throw $e;
                }
                // Azure answered (and billed the audio) without speech: keep
                // its status and time for the cost log (#1430 validation).
                $result = null;
                $noSpeech = $e;
                $text = '';
            }
            DB::transaction(function () use ($userId, $snapshot, $attempt, $lock, $text) {
                $user = User::find($userId);
                if (! $user) {
                    throw new TranscriptionRefused('Recurso indisponível.', 404);
                }
                [$m, $consents] = $this->current($user, (int) $snapshot['proposal_id'], $snapshot['id'], true);
                if ($m->only(self::IDENTITY) !== array_intersect_key($snapshot, array_flip(self::IDENTITY))
                    || $consents !== $snapshot['consents'] || ! $lock->isOwnedByCurrentProcess()) {
                    throw new TranscriptionRefused('A mensagem mudou entretanto.', 409);
                }
                // Fencing também em MyISAM; nunca um save() incondicional.
                if (! $this->store($snapshot, $attempt, $text)) {
                    throw new TranscriptionRefused('A tentativa já não é válida.', 409);
                }
            });
            Log::info('WhatsApp transcrição: concluída', [
                'message_id' => $snapshot['id'], 'endpoint' => 'fast',
                'audio_seconds' => $result?->audioSeconds, 'bytes' => $result?->bytes ?? (int) $snapshot['media_size'],
                'elapsed_ms' => $result?->elapsedMs ?? $noSpeech?->elapsedMs, 'http_status' => $result?->httpStatus ?? $noSpeech?->httpStatus,
                'no_speech' => $noSpeech !== null,
            ]);
        } catch (Throwable $e) {
            // SQL/erros remotos podem conter bindings/payload/chave. Nunca
            // reportar, encadear ou serializar a exceção nem a sua mensagem.
            $reason = $e instanceof SpeechTranscriptionException ? $e->reason : 'unavailable';
            try {
                $changed = $this->guardedRow($snapshot)->where('transcription_attempt', $attempt)
                    ->whereIn('transcription_status', ['pending', 'processing'])
                    ->update(['transcription_status' => 'failed', 'transcription_error' => $reason, 'updated_at' => now()]);
                $claimed = $claimed || (bool) $changed;
            } catch (Throwable) {
                // Lease expira e permite retry; não lançar bindings ao handler.
            }
            // A failed call to Azure may still be billed: log its status and
            // time, never its message (#1430 validation).
            Log::warning('WhatsApp transcrição: tentativa não concluída', ['message_id' => $snapshot['id'], 'reason' => $reason]
                + ($e instanceof SpeechTranscriptionException
                    ? ['http_status' => $e->httpStatus, 'elapsed_ms' => $e->elapsedMs, 'bytes' => (int) $snapshot['media_size']]
                    : []));
        } finally {
            // Uma callback repetida não liberta o lock da execução em curso.
            if ($claimed || ! $lock->isOwnedByCurrentProcess()) {
                $lock->release();
            }
        }
    }

    /** Revalida SEMPRE, incluindo cache/poll. Nenhum id alheio é revelado. */
    private function current(User $user, int $proposalId, int $messageId, bool $lockRows = false): array
    {
        $user = $user->fresh();
        if (! ProcessManagementAccess::allows($user)) {
            throw new TranscriptionRefused('Recurso indisponível.', 404);
        }
        $proposal = ProcessManagementAccess::proposalsQuery($user)->whereKey($proposalId)->when($lockRows, fn ($q) => $q->lockForUpdate())->first();
        // Exatamente a regra atual da rota áudio, sem matriz própria de roles.
        if (! $proposal || ! ProcessManagementAccess::canViewDocuments($user, $proposal)) {
            throw new TranscriptionRefused('Recurso indisponível.', 404);
        }
        $m = WhatsAppMessage::credit()->where('proposal_id', $proposalId)->whereKey($messageId)->when($lockRows, fn ($q) => $q->lockForUpdate())->first();
        if (! $m) {
            throw new TranscriptionRefused('Recurso indisponível.', 404);
        }
        $consents = ProposalRgpdConsent::where('proposal_id', $proposalId)->whereNull('superseded_at')
            ->where(fn ($q) => $q->whereNull('account_holder_id')->orWhere('account_holder_id', $m->account_holder_id))
            ->orderBy('id')->when($lockRows, fn ($q) => $q->lockForUpdate())->get(['id', 'signed_at', 'rejected_at', 'sent_at']);
        if ($proposal->stage === 'Recusado RGPD' || $consents->contains(fn ($c) => $c->rejected_at !== null
            || ($c->signed_at === null && $c->sent_at?->copy()->startOfDay()->lte(today()->subDays(8))))) {
            throw new TranscriptionRefused('Este processo já não permite transcrever (RGPD).', 409);
        }
        if (! self::isVoiceNote($m)) {
            throw new TranscriptionRefused('Só se transcrevem mensagens de voz guardadas.', 422);
        }
        $path = WhatsAppMediaService::safePathFor($m);
        $disk = Storage::disk(DocumentStorageService::DISK);
        $absolute = $path === null ? false : realpath($disk->path($path));
        $directory = realpath($disk->path(WhatsAppMediaService::DIRECTORY.'/'.$proposalId));
        if ($path === null || ! $disk->exists($path) || ! $absolute || ! $directory
            || dirname($absolute) !== $directory || is_link($disk->path($path))
            || pathinfo($path, PATHINFO_EXTENSION) !== WhatsAppMediaService::extensionFor((string) $m->media_mime)
            || ! str_starts_with((string) $m->media_mime, 'audio/')
            || ! preg_match('/^[a-f0-9]{64}$/', (string) $m->media_sha256)
            || ! hash_equals($m->media_sha256, (string) @hash_file('sha256', $absolute))) {
            throw new TranscriptionRefused('O ficheiro de áudio já não está disponível.', 404);
        }

        return [$m, $consents->map(fn ($c) => $c->getRawOriginal())->all()];
    }

    private function guardedRow(#[SensitiveParameter] array $snapshot)
    {
        $query = DB::table('whatsapp_messages')->where('id', $snapshot['id'])
            ->where('media_status', WhatsAppMediaService::STATUS_STORED)->where('media_type', 'audio');
        foreach (self::IDENTITY as $column) {
            $query->where($column, $snapshot[$column]);
        }
        $query->whereExists(fn ($q) => $q->selectRaw('1')->from('proposals')
            ->whereColumn('proposals.id', 'whatsapp_messages.proposal_id')->where('stage', '<>', 'Recusado RGPD'));
        // Inclui a ausência de consentimentos legados: um novo consentimento
        // ou uma retirada não pode passar entre a revalidação e o UPDATE.
        $query->whereRaw('(SELECT COUNT(*) FROM proposal_rgpd_consents WHERE proposal_rgpd_consents.proposal_id = whatsapp_messages.proposal_id AND superseded_at IS NULL AND (account_holder_id IS NULL OR account_holder_id = whatsapp_messages.account_holder_id)) = ?', [count($snapshot['consents'])]);
        foreach ($snapshot['consents'] as $consent) {
            $query->whereExists(function ($q) use ($consent) {
                $q->selectRaw('1')->from('proposal_rgpd_consents')->where('id', $consent['id'])
                    ->whereNull('rejected_at')->whereNull('superseded_at');
                foreach (['signed_at', 'sent_at'] as $column) {
                    $q->where($column, $consent[$column]);
                }
            });
        }

        return $query;
    }

    private function store(#[SensitiveParameter] array $snapshot, string $attempt, #[SensitiveParameter] string $text): bool
    {
        // QueryExecuted/debugbar não devem receber bindings do transcript.
        $connection = DB::connection();
        $events = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $connection->unsetEventDispatcher();
        $connection->disableQueryLog();
        try {
            return (bool) $this->guardedRow($snapshot)->where('transcription_attempt', $attempt)
                ->where('transcription_status', 'processing')->update([
                    'transcription' => $text, 'transcribed_at' => now(),
                    'transcription_status' => 'completed', 'transcription_error' => null, 'updated_at' => now(),
                ]);
        } finally {
            if ($events) {
                $connection->setEventDispatcher($events);
            }
            if ($logging) {
                $connection->enableQueryLog();
            }
        }
    }
}
