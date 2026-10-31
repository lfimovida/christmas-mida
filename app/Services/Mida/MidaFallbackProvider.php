<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaConfiguredProvider;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * LF-100059 — an ordered chain of providers: Fireworks (FIREWORKS_MODEL), then
 * Fireworks (FIREWORKS_FALLBACK_MODEL) if set, then Azure only when
 * MIDA_AI_FALLBACK_AZURE=true. Built by MidaProviderFactory; with a single leg
 * it only adds the «who answered» log line.
 *
 * The next leg runs only after a PROVIDER failure — a MidaProviderException
 * (non-2xx after the leg's own 429 retries) or an unreachable endpoint. A turn
 * timeout, a revoked context or a missing key is not a reason to ask someone
 * else and is rethrown as is.
 *
 * A stream that already emitted text never falls back: the user has seen part
 * of the reply, and a second provider would append a different one to it.
 */
class MidaFallbackProvider implements MidaConfiguredProvider
{
    private ?MidaConfiguredProvider $answered = null;

    /** @param  list<MidaConfiguredProvider>  $legs */
    public function __construct(private array $legs)
    {
        if ($legs === []) {
            throw new InvalidArgumentException('MidaFallbackProvider needs at least one provider.');
        }
        $this->legs = array_values($legs);
    }

    /** The configured (first) provider: error tags and cache keys stay stable across fallbacks. */
    public function name(): string
    {
        return $this->legs[0]->name();
    }

    /** The model that answered the last call, or the configured one before any call. */
    public function model(): string
    {
        return ($this->answered ?? $this->legs[0])->model();
    }

    /** Provider name that answered the last call (null before any call). */
    public function answeredBy(): ?string
    {
        return $this->answered?->name();
    }

    /** @return list<MidaConfiguredProvider> */
    public function legs(): array
    {
        return $this->legs;
    }

    public function withTurnBudget(float $deadline, Closure $assertActive): self
    {
        $copy = clone $this;
        $copy->answered = null;
        $copy->legs = array_map(fn (MidaConfiguredProvider $leg) => $leg->withTurnBudget($deadline, $assertActive), $this->legs);

        return $copy;
    }

    public function chat(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools = []): array
    {
        return $this->run(fn (MidaConfiguredProvider $leg) => $leg->chat($messages, $tools), fn () => true);
    }

    public function chatStream(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools, callable $onDelta): array
    {
        $emitted = false;
        $forward = function (string $text) use ($onDelta, &$emitted): void {
            $emitted = true;
            $onDelta($text);
        };

        return $this->run(fn (MidaConfiguredProvider $leg) => $leg->chatStream($messages, $tools, $forward), function () use (&$emitted) {
            return ! $emitted;
        });
    }

    /**
     * @param  Closure(MidaConfiguredProvider): array  $call
     * @param  Closure(): bool  $mayFallBack
     */
    private function run(Closure $call, Closure $mayFallBack): array
    {
        $this->answered = null;
        $last = count($this->legs) - 1;
        foreach ($this->legs as $i => $leg) {
            $startedAt = microtime(true);
            try {
                $result = $call($leg);
            } catch (Throwable $e) {
                if ($i === $last || ! self::isProviderFailure($e) || ! $mayFallBack()) {
                    // Which phase the leg was in (headers, first token, mid-stream, 429 wait).
                    Log::warning('Mida provider failed', [
                        'provider' => $leg->name(),
                        'model' => $leg->model(),
                        'fallback' => $i > 0,
                        'status' => $e instanceof MidaProviderException ? $e->status : null,
                        'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    ] + self::telemetry($leg));
                    throw $e;
                }
                $next = $this->legs[$i + 1];
                Log::warning('Mida provider failed — falling back', [
                    'from_provider' => $leg->name(),
                    'from_model' => $leg->model(),
                    'to_provider' => $next->name(),
                    'to_model' => $next->model(),
                    'status' => $e instanceof MidaProviderException ? $e->status : null,
                    'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ] + self::telemetry($leg));

                continue;
            }

            $this->answered = $leg;
            Log::info('Mida provider answered', [
                'provider' => $leg->name(),
                'model' => $leg->model(),
                'fallback' => $i > 0,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ] + self::telemetry($leg));

            return $result;
        }

        throw new RuntimeException('unreachable');
    }

    /**
     * The leg's last-call telemetry (timings, tokens, 429s, request id; no
     * content), for the answered/failed lines.
     *
     * @return array<string, mixed>
     */
    private static function telemetry(MidaConfiguredProvider $leg): array
    {
        return $leg instanceof AzureOpenAIProvider ? $leg->lastCallTelemetry() : [];
    }

    private static function isProviderFailure(Throwable $e): bool
    {
        return $e instanceof MidaProviderException
            || ($e instanceof RuntimeException && $e->getMessage() === AzureOpenAIProvider::UNREACHABLE_MESSAGE);
    }
}
