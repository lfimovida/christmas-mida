<?php

namespace App\Services\Mida;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-1784 (a) — one `mida_ai_usage` row per model call, written in the
 * provider layer so every AI consumer is covered without touching each one.
 *
 * Who called is read from the call stack: the nearest frame whose class is a
 * key of MidaProviderFactory::CONSUMERS (MidaProviderConsumerGuardTest keeps
 * that list complete, so a new consumer is attributed as soon as it is
 * declared). No consumer on the stack (a test, tinker) = consumer null.
 *
 * Only numbers and technical ids: never prompts, answers or tool arguments.
 * Recording never breaks the caller: any failure is swallowed and logged once
 * per process (class name only).
 *
 * Retention (usage per employee is personal data): rows older than
 * RETENTION_DAYS are deleted, opportunistically on write (1 in PRUNE_ODDS),
 * and with the account (User::deleting). The prune on write is skipped
 * inside a caller's transaction.
 *
 * Known limit: an embeddings request that times out (ConnectionException,
 * no HTTP status) leaves no row; HTTP error statuses are recorded as failed.
 */
final class MidaAiUsageRecorder
{
    public const TABLE = 'mida_ai_usage';

    public const RETENTION_DAYS = 90;

    public const PRUNE_ODDS = 200;

    /** Stack frames inspected to find the consumer; a chat turn sits well inside this. */
    private const STACK_DEPTH = 80;

    /** @var array{conversation_id?: int} */
    private static array $context = [];

    private static bool $failureLogged = false;

    /** Test hook: force (true/false) or leave to chance (null) the prune on write. */
    public static ?bool $pruneOnWrite = null;

    /** Test hook: the transaction level that counts as "no caller transaction" (RefreshDatabase opens one). */
    public static int $baseTransactionLevel = 0;

    /**
     * Run $callback with extra ids attached to every row it records (today:
     * the Mida conversation). Nested calls restore the outer context.
     *
     * @param  array{conversation_id?: int}  $context
     */
    public static function during(array $context, Closure $callback): mixed
    {
        $outer = self::$context;
        self::$context = array_merge($outer, array_filter($context, static fn ($v) => $v !== null));
        try {
            return $callback();
        } finally {
            self::$context = $outer;
        }
    }

    /**
     * @param  array<string, mixed>  $telemetry  AzureOpenAIProvider::lastCallTelemetry() shape
     */
    public static function recordChat(string $provider, ?string $model, array $telemetry): void
    {
        self::write([
            'provider' => $provider,
            'model' => $model,
            'kind' => 'chat',
            'outcome' => ($telemetry['outcome'] ?? '') === 'ok' ? 'ok' : 'failed',
            'streaming' => (bool) ($telemetry['streaming'] ?? false),
            'attempts' => self::int($telemetry['attempts'] ?? 1) ?? 1,
            'prompt_tokens' => self::int($telemetry['prompt_tokens'] ?? null),
            'completion_tokens' => self::int($telemetry['completion_tokens'] ?? null),
            'cached_tokens' => self::int($telemetry['cached_tokens'] ?? null),
            'reasoning_tokens' => self::int($telemetry['reasoning_tokens'] ?? null),
            'duration_ms' => self::int($telemetry['end_ms'] ?? null),
        ]);
    }

    public static function recordEmbedding(?string $model, ?int $promptTokens, bool $ok, int $attempts, ?int $durationMs): void
    {
        self::write([
            'provider' => 'azure',
            'model' => $model,
            'kind' => 'embedding',
            'outcome' => $ok ? 'ok' : 'failed',
            'streaming' => false,
            'attempts' => max(1, $attempts),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => null,
            'cached_tokens' => null,
            'reasoning_tokens' => null,
            'duration_ms' => $durationMs,
        ]);
    }

    /**
     * LF-1919 — one gpt-realtime response, as the BROWSER reported it from its
     * `response.done` (the audio goes browser → Azure; the server never sees the
     * call). `client_reported` marks the row so it is never read as measured.
     * The counts arrive already clamped (MidaRealtimeSession::clampUsage).
     * Only the tokens are recorded (split audio/text); pricing them for the chat
     * is out of scope here (the Meet realtime tariffs are LF-1920's, Meet only).
     *
     * @param  array{input_text: int, input_audio: int, cached_text: int, cached_audio: int, output_text: int, output_audio: int}  $usage
     */
    public static function recordRealtime(?string $model, array $usage): void
    {
        $input = $usage['input_text'] + $usage['input_audio'];
        $output = $usage['output_text'] + $usage['output_audio'];
        self::write([
            'provider' => 'azure',
            'model' => $model,
            'kind' => 'realtime',
            'outcome' => 'ok',
            'streaming' => true,
            'attempts' => 1,
            'prompt_tokens' => $input,
            'completion_tokens' => $output,
            'cached_tokens' => $usage['cached_text'] + $usage['cached_audio'],
            'reasoning_tokens' => null,
            'duration_ms' => null,
            'input_text_tokens' => $usage['input_text'],
            'input_audio_tokens' => $usage['input_audio'],
            'cached_audio_tokens' => $usage['cached_audio'],
            'output_text_tokens' => $usage['output_text'],
            'output_audio_tokens' => $usage['output_audio'],
            'client_reported' => true,
        ]);
    }

    /** Delete rows past the retention window; returns how many went. */
    public static function prune(): int
    {
        return DB::table(self::TABLE)
            ->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))
            ->delete();
    }

    /** @return array{0: ?string, 1: ?string} [consumer class, its feature] */
    public static function consumerFromStack(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::STACK_DEPTH) as $frame) {
            $class = $frame['class'] ?? null;
            if ($class !== null && isset(MidaProviderFactory::CONSUMERS[$class])) {
                return [$class, MidaProviderFactory::CONSUMERS[$class]];
            }
        }

        return [null, null];
    }

    /** @param  array<string, mixed>  $row */
    private static function write(array $row): void
    {
        try {
            [$consumer, $feature] = self::consumerFromStack();
            DB::table(self::TABLE)->insert($row + [
                'user_id' => self::userId(),
                'consumer' => $consumer,
                'feature' => $feature,
                'conversation_id' => self::$context['conversation_id'] ?? null,
                'created_at' => now(),
            ]);

            // Never inside a caller's transaction: a deadlock on the DELETE
            // would roll back the caller's work while we swallow the error.
            if (DB::transactionLevel() <= self::$baseTransactionLevel && (self::$pruneOnWrite ?? random_int(1, self::PRUNE_ODDS) === 1)) {
                self::prune();
            }
        } catch (Throwable $e) {
            if (! self::$failureLogged) {
                self::$failureLogged = true;
                Log::warning('Mida AI usage not recorded', ['exception' => $e::class]);
            }
        }
    }

    private static function userId(): ?int
    {
        try {
            $id = auth()->id();
        } catch (Throwable) {
            return null;
        }

        return is_numeric($id) ? (int) $id : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
