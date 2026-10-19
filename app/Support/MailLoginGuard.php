<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * LF-100519 — the global cap on failed logins per mail host.
 *
 * The mail host (cPanel/dovecot) bans the source IP after 5 failed logins in
 * an hour, and that IP is shared by every app on the server. The breaker
 * (MailCircuitBreaker) and the mailbox poller each stop their own path, but
 * the platform SMTP, the managers' SMTP (Mail::build), the IMAP poller, the
 * on-demand reads and the «ligar caixa» test all log in to the same host:
 * this guard counts every refused login against the host, in the shared
 * cache, and above MAX_FAILURES_PER_HOUR nobody even tries until the oldest
 * failure leaves the one-hour window.
 */
final class MailLoginGuard
{
    public const MAX_FAILURES_PER_HOUR = 2;

    public const WINDOW_SECONDS = 3600;

    /** The reason recorded on a send or a read that was not attempted. */
    public const REASON = 'limite de logins falhados no servidor de email atingido';

    public const KEY_PREFIX = 'mail:login-failures:';

    /** May a login be attempted against this host right now? */
    public static function allows(string $host): bool
    {
        if (($host = self::normalise($host)) === '') {
            return true;
        }

        return count(self::failuresWithin($host)) < self::MAX_FAILURES_PER_HOUR;
    }

    /**
     * A refused login. $path says who ('smtp:default', 'smtp:mailbox',
     * 'imap'); $context carries technical ids only, never addresses.
     *
     * @return int failures against the host in the last hour, this one included
     */
    public static function recordFailure(string $host, string $path, array $context = []): int
    {
        if (($host = self::normalise($host)) === '') {
            return 0;
        }

        $failures = self::withLock($host, function () use ($host): array {
            $failures = self::failuresWithin($host);
            $failures[] = now()->toIso8601String();
            try {
                Cache::put(self::key($host), $failures, self::WINDOW_SECONDS);
            } catch (\Throwable) {
                // a cache that is down cannot stop the email
            }

            return $failures;
        });

        $count = count($failures);
        $capped = $count >= self::MAX_FAILURES_PER_HOUR;
        Log::warning(
            $capped
                ? 'Email: login recusado pelo servidor de email; limite por hora atingido, sem novas tentativas até à hora indicada.'
                : 'Email: login recusado pelo servidor de email.',
            $context + [
                'host' => $host,
                'path' => $path,
                'failures_last_hour' => $count,
                'max_per_hour' => self::MAX_FAILURES_PER_HOUR,
                'next_attempt_at' => $capped ? self::nextAttemptAt($host)?->toIso8601String() : null,
            ]
        );

        return $count;
    }

    /** Logs that a login was NOT attempted because the cap is reached. */
    public static function denied(string $host, string $path, array $context = []): void
    {
        Log::warning('Email: login não tentado; limite de logins falhados por hora atingido.', $context + [
            'host' => self::normalise($host),
            'path' => $path,
            'next_attempt_at' => self::nextAttemptAt($host)?->toIso8601String(),
        ]);
    }

    /** When the oldest failure in the window expires, or null when nothing is blocking. */
    public static function nextAttemptAt(string $host): ?Carbon
    {
        $failures = self::failuresWithin(self::normalise($host));
        if (count($failures) < self::MAX_FAILURES_PER_HOUR) {
            return null;
        }
        sort($failures);
        // The (count - max + 1)-th oldest failure must leave the window first.
        $blocking = $failures[count($failures) - self::MAX_FAILURES_PER_HOUR];

        return Carbon::parse($blocking)->addSeconds(self::WINDOW_SECONDS);
    }

    /** @return list<string> ISO 8601 timestamps of the failures still inside the window */
    public static function failuresWithin(string $host): array
    {
        try {
            $stored = Cache::get(self::key(self::normalise($host)), []);
        } catch (\Throwable) {
            return [];
        }
        if (! is_array($stored)) {
            return [];
        }
        $floor = now()->subSeconds(self::WINDOW_SECONDS);

        return array_values(array_filter($stored, function ($at) use ($floor): bool {
            try {
                return is_string($at) && Carbon::parse($at)->greaterThan($floor);
            } catch (\Throwable) {
                return false;
            }
        }));
    }

    public static function reset(string $host): void
    {
        try {
            Cache::forget(self::key(self::normalise($host)));
        } catch (\Throwable) {
        }
    }

    /** The host of the platform's default mailer ('' for array/log). */
    public static function defaultSmtpHost(): string
    {
        $mailer = (string) config('mail.default');

        return (string) (config("mail.mailers.{$mailer}.host") ?? '');
    }

    private static function key(string $host): string
    {
        return self::KEY_PREFIX . $host;
    }

    public static function normalise(string $host): string
    {
        return strtolower(trim($host));
    }

    /** Serialises the read-modify-write; without a working lock it still records. */
    private static function withLock(string $host, \Closure $work): mixed
    {
        try {
            return Cache::lock(self::key($host) . ':lock', 5)->block(3, $work);
        } catch (LockTimeoutException) {
            return $work();
        } catch (\Throwable) {
            return $work();
        }
    }
}
