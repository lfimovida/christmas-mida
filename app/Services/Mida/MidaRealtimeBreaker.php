<?php

namespace App\Services\Mida;

use Illuminate\Support\Facades\Cache;

/**
 * LF-1919 — circuit breaker for the gpt-realtime session mint, app-wide (in the
 * cache), the same idea as the Meet worker's fallback: a deployment that is down
 * must not cost every person a timeout before their voice falls back.
 *
 *  closed    — every mint goes to Azure; a success resets the failure count.
 *  open      — after MIDA_REALTIME_BREAKER_FAILURES consecutive failures, for
 *              MIDA_REALTIME_BREAKER_COOLDOWN seconds nobody calls Azure: the
 *              session endpoint answers 503 + fallback at once.
 *  half-open — after the cooldown ONE request (an atomic Cache::add) may try;
 *              its success closes the breaker, its failure opens it again.
 *
 * A browser-reported WebRTC failure (reportClientFailure) counts as a failure
 * only while the breaker is CLOSED, at most one per user per cooldown window, and
 * it can only add failures — no client call ever resets or closes the breaker.
 * With the default threshold of 3, one person alone cannot open it; and a report
 * never re-opens a half-open breaker (a1 LOW-4: one person could otherwise keep
 * realtime off for everyone, cooldown after cooldown). Only the server's own
 * probe decides a half-open breaker.
 */
final class MidaRealtimeBreaker
{
    private const FAILURES = 'mida.realtime.breaker.failures';

    private const OPEN_UNTIL = 'mida.realtime.breaker.open_until';

    private const PROBE = 'mida.realtime.breaker.probe';

    private const CLIENT = 'mida.realtime.breaker.client.';

    /** How long the counters live without news: a few cooldowns, never forever. */
    private function ttl(): int
    {
        return max(60, self::cooldown() * 4);
    }

    public static function threshold(): int
    {
        $raw = config('services.mida.realtime.breaker_failures');

        return is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : 3;
    }

    public static function cooldown(): int
    {
        $raw = config('services.mida.realtime.breaker_cooldown');

        return is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : 300;
    }

    /** closed | open | half_open */
    public function state(): string
    {
        $until = Cache::get(self::OPEN_UNTIL);
        if (! is_int($until)) {
            return 'closed';
        }

        return now()->getTimestamp() < $until ? 'open' : 'half_open';
    }

    /**
     * May this request call Azure? Closed: yes. Open: no. Half-open: only the
     * first caller (the probe); everyone else is refused until it reports.
     */
    public function allowsAttempt(): bool
    {
        return match ($this->state()) {
            'closed' => true,
            'open' => false,
            default => Cache::add(self::PROBE, 1, self::cooldown()),
        };
    }

    public function recordSuccess(): void
    {
        Cache::forget(self::FAILURES);
        Cache::forget(self::OPEN_UNTIL);
        Cache::forget(self::PROBE);
    }

    public function recordFailure(): void
    {
        $state = $this->state();
        if ($state === 'open') {
            return;   // already open: a late failure never stretches the cooldown
        }
        $halfOpen = $state === 'half_open';
        $failures = (int) Cache::get(self::FAILURES, 0) + 1;
        Cache::put(self::FAILURES, $failures, $this->ttl());

        if ($halfOpen || $failures >= self::threshold()) {
            Cache::put(self::OPEN_UNTIL, now()->getTimestamp() + self::cooldown(), $this->ttl());
            Cache::forget(self::PROBE);
        }
    }

    /**
     * The browser says WebRTC never came up. Counts once per user per cooldown
     * window and only while closed; returns whether it was counted. Never resets
     * anything, never touches an open or half-open breaker.
     */
    public function reportClientFailure(int $userId): bool
    {
        if ($this->state() !== 'closed') {
            return false;
        }
        if (! Cache::add(self::CLIENT.$userId, 1, self::cooldown())) {
            return false;
        }
        $this->recordFailure();

        return true;
    }

    public function failures(): int
    {
        return (int) Cache::get(self::FAILURES, 0);
    }
}
