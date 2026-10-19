<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * LF-100519 — the cap on failed logins against a mail host.
 *
 * The mail host (cPanel/dovecot) bans the source IP after 5 failed logins in
 * an hour, and that IP is shared by every app on the server. The breaker
 * (MailCircuitBreaker) and the mailbox poller each stop their own path, but
 * the platform SMTP, the managers' SMTP (Mail::build), the IMAP poller, the
 * on-demand reads and the «ligar caixa» test all log in to the same host:
 * this guard counts every refused login in the shared cache, and a login that
 * would go over a cap is not even tried until the oldest failure leaves the
 * one-hour window.
 *
 * LF-100521 — two counts, both over the same rolling hour:
 *
 *  - per ACCOUNT (host + username, SMTP and IMAP together, case-insensitive):
 *    MAX_FAILURES_PER_ACCOUNT_PER_HOUR = 2. A manager who types a wrong
 *    password twice stops retrying HER account for the hour; the other
 *    accounts on the host, the platform mailer's included, keep working.
 *    The platform mailer's own account is an account like any other.
 *  - per HOST (every account): MAX_FAILURES_PER_HOST_PER_HOUR = 3. When the
 *    budget is spent, nobody logs in to that host for the hour: that is the
 *    ban protection. 3, not 4, out of the host's 5: one login can pass the
 *    check while another is still in flight (the check and the count are not
 *    one atomic step), and mida-meet (tools/mida-meet) keeps its own count
 *    from the same IP (it stops at its first refusal). 3 + 1 + 1 = 5 is the
 *    worst case, never more.
 *
 * Before LF-100521 there was only the host count, with a cap of 2: since the
 * platform MAIL_HOST is the managers' host (mail.lfimovida.pt), one manager's
 * wrong password held back all platform mail for up to an hour.
 *
 * A failure recorded without a username counts against the host only. The
 * cache keys carry a hash of the username, never the address; the logs too.
 */
final class MailLoginGuard
{
    public const MAX_FAILURES_PER_ACCOUNT_PER_HOUR = 2;

    public const MAX_FAILURES_PER_HOST_PER_HOUR = 3;

    public const WINDOW_SECONDS = 3600;

    /** The reason recorded on a send or a read that was not attempted. */
    public const REASON = 'limite de logins falhados no servidor de email atingido';

    public const KEY_PREFIX = 'mail:login-failures:';

    /**
     * May a login be attempted against this host right now? With a username,
     * also checks that account; without one, the host budget only.
     */
    public static function allows(string $host, ?string $username = null): bool
    {
        return self::nextAttemptAt($host, $username) === null;
    }

    /**
     * A refused login. $path says who ('smtp:default', 'smtp:mailbox',
     * 'imap'); $context carries technical ids only, never addresses.
     *
     * @return int failures against the host in the last hour, this one included
     */
    public static function recordFailure(string $host, string $path, array $context = [], ?string $username = null): int
    {
        if (($host = self::normalise($host)) === '') {
            return 0;
        }
        $account = self::accountKey($host, $username);

        [$hostCount, $accountCount] = self::withLock($host, function () use ($host, $account): array {
            $hostCount = self::append(self::key($host));
            $accountCount = $account === null ? 0 : self::append($account);

            return [$hostCount, $accountCount];
        });

        $capped = self::nextAttemptAt($host, $username);
        Log::warning(
            $capped !== null
                ? 'Email: login recusado pelo servidor de email; limite por hora atingido, sem novas tentativas até à hora indicada.'
                : 'Email: login recusado pelo servidor de email.',
            $context + [
                'host' => $host,
                'path' => $path,
                'account' => self::accountTag($username),
                'failures_last_hour' => $hostCount,
                'max_per_hour' => self::MAX_FAILURES_PER_HOST_PER_HOUR,
                'account_failures_last_hour' => $account === null ? null : $accountCount,
                'max_per_account' => self::MAX_FAILURES_PER_ACCOUNT_PER_HOUR,
                'host_capped' => ! self::allows($host),
                'next_attempt_at' => $capped?->toIso8601String(),
            ]
        );

        return $hostCount;
    }

    /** Logs that a login was NOT attempted because a cap is reached. */
    public static function denied(string $host, string $path, array $context = [], ?string $username = null): void
    {
        Log::warning('Email: login não tentado; limite de logins falhados por hora atingido.', $context + [
            'host' => self::normalise($host),
            'path' => $path,
            'account' => self::accountTag($username),
            'host_capped' => ! self::allows($host),
            'next_attempt_at' => self::nextAttemptAt($host, $username)?->toIso8601String(),
        ]);
    }

    /**
     * When a login on this host (and account, when given) may be tried again:
     * the later of the host's and the account's, or null when nothing blocks.
     */
    public static function nextAttemptAt(string $host, ?string $username = null): ?Carbon
    {
        if (($host = self::normalise($host)) === '') {
            return null;
        }
        $hostUntil = self::blockedUntil(self::failuresWithin($host), self::MAX_FAILURES_PER_HOST_PER_HOUR);
        $account = self::accountKey($host, $username);
        $accountUntil = $account === null
            ? null
            : self::blockedUntil(self::readWindow($account), self::MAX_FAILURES_PER_ACCOUNT_PER_HOUR);

        if ($hostUntil === null || $accountUntil === null) {
            return $hostUntil ?? $accountUntil;
        }

        return $hostUntil->greaterThan($accountUntil) ? $hostUntil : $accountUntil;
    }

    /**
     * @return list<string> ISO 8601 timestamps of the failures still inside the
     *                      window: the host's, or that account's when given
     */
    public static function failuresWithin(string $host, ?string $username = null): array
    {
        $host = self::normalise($host);
        if ($username !== null) {
            $account = self::accountKey($host, $username);

            return $account === null ? [] : self::readWindow($account);
        }

        return self::readWindow(self::key($host));
    }

    /** Forgets the host's count, and that account's when given. */
    public static function reset(string $host, ?string $username = null): void
    {
        $host = self::normalise($host);
        try {
            Cache::forget(self::key($host));
            if (($account = self::accountKey($host, $username)) !== null) {
                Cache::forget($account);
            }
        } catch (\Throwable) {
        }
    }

    /** The host of the platform's default mailer ('' for array/log). */
    public static function defaultSmtpHost(): string
    {
        $mailer = (string) config('mail.default');

        return (string) (config("mail.mailers.{$mailer}.host") ?? '');
    }

    /** The account the platform's default mailer logs in with ('' when it does not authenticate). */
    public static function defaultSmtpUsername(): string
    {
        $mailer = (string) config('mail.default');

        return (string) (config("mail.mailers.{$mailer}.username") ?? '');
    }

    private static function key(string $host): string
    {
        return self::KEY_PREFIX . $host;
    }

    /** Null without a username: the failure is the host's only. */
    private static function accountKey(string $host, ?string $username): ?string
    {
        $username = self::normalise((string) $username);
        if ($host === '' || $username === '') {
            return null;
        }

        return self::KEY_PREFIX . $host . ':account:' . hash('sha256', $username);
    }

    /** A short, stable tag of the account for the logs (never the address). */
    private static function accountTag(?string $username): ?string
    {
        $username = self::normalise((string) $username);

        return $username === '' ? null : substr(hash('sha256', $username), 0, 12);
    }

    public static function normalise(string $host): string
    {
        return strtolower(trim($host));
    }

    /** @param list<string> $failures */
    private static function blockedUntil(array $failures, int $max): ?Carbon
    {
        if (count($failures) < $max) {
            return null;
        }
        sort($failures);
        // The (count - max + 1)-th oldest failure must leave the window first.
        $blocking = $failures[count($failures) - $max];

        return Carbon::parse($blocking)->addSeconds(self::WINDOW_SECONDS);
    }

    /** Adds a failure now to the list under $key; returns the count inside the window. */
    private static function append(string $key): int
    {
        $failures = self::readWindow($key);
        $failures[] = now()->toIso8601String();
        try {
            Cache::put($key, $failures, self::WINDOW_SECONDS);
        } catch (\Throwable) {
            // a cache that is down cannot stop the email
        }

        return count($failures);
    }

    /** @return list<string> */
    private static function readWindow(string $key): array
    {
        try {
            $stored = Cache::get($key, []);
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
