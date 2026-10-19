<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * LF-100519 — the cap on failed logins against a mail host.
 *
 * The mail host (cPanel/dovecot + csf) bans the source IP at the 5th failed
 * login in an hour, and that IP is shared by every app on the server. The
 * breaker (MailCircuitBreaker) and the mailbox poller each stop their own
 * path, but the platform SMTP, the managers' SMTP (Mail::build), the IMAP
 * poller, the on-demand reads and the «ligar caixa» test all log in to the
 * same host: this guard counts every login in the shared cache, and a login
 * that could go over a cap is not even tried until the oldest failure leaves
 * the one-hour window.
 *
 * LF-100521 — the counts, all over the same rolling hour, per host:
 *
 *  - two POOLS, so that one side cannot spend the other's budget:
 *    · POOL_PLATFORM, the configured mailers (MAIL_HOST / MAIL_USERNAME):
 *      1 failed login an hour;
 *    · POOL_MAILBOXES, every manager's own SMTP and IMAP (and «ligar caixa»):
 *      2 failed logins an hour, shared by all managers.
 *    A manager's wrong password therefore never stops the platform mail
 *    (client emails, reminders), however many mailboxes are stale.
 *  - per ACCOUNT (host + username, both pools, SMTP and IMAP together,
 *    case-insensitive): 2 an hour. A manager who types a wrong password
 *    twice stops retrying HER account; the other managers keep their share.
 *
 * Reserve before login: under the per-host lock, a login takes a slot in its
 * pool and its account BEFORE it talks to the server; success gives the slot
 * back, a refusal keeps it as the failure. Logins in flight thus count against
 * the caps, and N parallel Apache workers (QUEUE_CONNECTION=sync) cannot all
 * pass the check and all fail. A login that finds the caps full only because
 * of logins still in flight waits for them (up to WAIT_SECONDS) instead of
 * failing at once; a slot in flight for longer than IN_FLIGHT_SECONDS (a
 * process that died mid-login) counts as a failure.
 *
 * Worst case in an hour from this app: 1 (platform) + 2 (mailboxes) = 3
 * failed logins, in flight included. mida-meet (tools/mida-meet) keeps its
 * own count from the same IP and stops at its first refusal: 3 + 1 = 4,
 * one below the ban.
 *
 * Before LF-100521 there was a single count per host with a cap of 2 and the
 * check came after the login: since MAIL_HOST is the managers' host
 * (mail.lfimovida.pt), one manager's wrong password held back all platform
 * mail for up to an hour.
 *
 * Known limits: host and username are compared as trimmed lowercase strings
 * (a bare local part and the full address are two accounts; two spellings of
 * one host are two hosts). The cache keys and the log tag carry an unsalted
 * sha256 of the username: pseudonymous, not anonymous. Without a working
 * cache lock the reservation still happens, but is no longer atomic.
 */
final class MailLoginGuard
{
    public const POOL_PLATFORM = 'platform';

    public const POOL_MAILBOXES = 'mailboxes';

    /** Failed logins an hour per pool on one host. */
    public const MAX_FAILURES_PER_POOL_PER_HOUR = [
        self::POOL_PLATFORM => 1,
        self::POOL_MAILBOXES => 2,
    ];

    public const MAX_FAILURES_PER_ACCOUNT_PER_HOUR = 2;

    /** The sum of the pools: what this app can cost the host in an hour. */
    public const MAX_FAILURES_PER_HOST_PER_HOUR = 3;

    public const WINDOW_SECONDS = 3600;

    /** How long a login waits for the logins in flight before giving up. */
    public const WAIT_SECONDS = 10;

    /** A slot still in flight after this long is a login that never came back: a failure. */
    public const IN_FLIGHT_SECONDS = 120;

    private const WAIT_STEP_MS = 250;

    /** The reason recorded on a send or a read that was not attempted. */
    public const REASON = 'limite de logins falhados no servidor de email atingido';

    public const KEY_PREFIX = 'mail:login-failures:';

    /** The pool a login path belongs to: the managers' SMTP and IMAP, or the platform. */
    public static function poolFor(string $path): string
    {
        return in_array($path, ['imap', 'smtp:mailbox'], true) ? self::POOL_MAILBOXES : self::POOL_PLATFORM;
    }

    /**
     * Takes a slot for a login BEFORE it is attempted. Returns the slot's id,
     * to hand to released() or refused(), or null when the login must not be
     * tried (a cap is full of failures, or stayed full of logins in flight for
     * WAIT_SECONDS). '' when there is no host (array/log): nothing to count.
     */
    public static function reserve(string $host, string $path, ?string $username = null): ?string
    {
        if (($host = self::normalise($host)) === '') {
            return '';
        }
        $pool = self::poolFor($path);
        $keys = self::keysFor($host, $pool, $username);
        $id = (string) Str::uuid();

        for ($try = 0, $tries = (int) (self::WAIT_SECONDS * 1000 / self::WAIT_STEP_MS); ; $try++) {
            $verdict = self::withLock($host, function () use ($host, $pool, $username, $keys, $id): string {
                if (self::blockedUntil($host, $username, $pool, settledOnly: true) !== null) {
                    return 'full';
                }
                if (self::blockedUntil($host, $username, $pool) !== null) {
                    return 'wait';
                }
                foreach ($keys as $key) {
                    self::put($key, [...self::entries($key), ['at' => now()->toIso8601String(), 'id' => $id, 'flight' => true]]);
                }

                return 'ok';
            });

            if ($verdict === 'ok') {
                return $id;
            }
            if ($verdict === 'full' || $try >= $tries) {
                return null;
            }
            Sleep::usleep(self::WAIT_STEP_MS * 1000);
        }
    }

    /** The login went through (or failed without a refusal): the slot is given back. */
    public static function released(string $host, ?string $id, string $path, ?string $username = null): void
    {
        if (($host = self::normalise($host)) === '' || ! $id) {
            return;
        }
        $keys = self::keysFor($host, self::poolFor($path), $username);
        self::withLock($host, function () use ($keys, $id): void {
            foreach ($keys as $key) {
                self::put($key, array_values(array_filter(self::entries($key), fn (array $e) => $e['id'] !== $id)));
            }
        });
    }

    /**
     * The server refused the login: the slot stays, as a failure, for the
     * hour. $context carries technical ids only, never addresses.
     *
     * @return int failures and logins in flight against the host in the last hour
     */
    public static function refused(string $host, ?string $id, string $path, array $context = [], ?string $username = null): int
    {
        if (($host = self::normalise($host)) === '') {
            return 0;
        }
        if (! $id) {
            return self::recordFailure($host, $path, $context, $username);
        }
        $keys = self::keysFor($host, self::poolFor($path), $username);
        self::withLock($host, function () use ($keys, $id): void {
            foreach ($keys as $key) {
                self::put($key, array_map(fn (array $e) => $e['id'] === $id ? ['flight' => false] + $e : $e, self::entries($key)));
            }
        });

        return self::logRefusal($host, $path, $context, $username);
    }

    /**
     * A refused login that had no slot (e.g. a reconnect inside a send).
     *
     * @return int failures and logins in flight against the host in the last hour
     */
    public static function recordFailure(string $host, string $path, array $context = [], ?string $username = null): int
    {
        if (($host = self::normalise($host)) === '') {
            return 0;
        }
        $keys = self::keysFor($host, self::poolFor($path), $username);
        self::withLock($host, function () use ($keys): void {
            foreach ($keys as $key) {
                self::put($key, [...self::entries($key), ['at' => now()->toIso8601String(), 'id' => null, 'flight' => false]]);
            }
        });

        return self::logRefusal($host, $path, $context, $username);
    }

    /**
     * May a login be attempted right now? With a pool, checks that pool (and
     * the account, when given); without one, whether the host as a whole
     * still has budget (MAX_FAILURES_PER_HOST_PER_HOUR).
     */
    public static function allows(string $host, ?string $username = null, ?string $pool = null): bool
    {
        return self::nextAttemptAt($host, $username, $pool) === null;
    }

    /** Logs that a login was NOT attempted because a cap is reached. */
    public static function denied(string $host, string $path, array $context = [], ?string $username = null): void
    {
        $pool = self::poolFor($path);
        Log::warning('Email: login não tentado; limite de logins falhados por hora atingido.', $context + [
            'host' => self::normalise($host),
            'path' => $path,
            'pool' => $pool,
            'account' => self::accountTag($username),
            'next_attempt_at' => self::nextAttemptAt($host, $username, $pool)?->toIso8601String(),
        ]);
    }

    /**
     * When a login may be tried again (the latest of the caps that apply), or
     * null when nothing blocks. Logins in flight count.
     */
    public static function nextAttemptAt(string $host, ?string $username = null, ?string $pool = null): ?Carbon
    {
        return self::blockedUntil(self::normalise($host), $username, $pool);
    }

    /**
     * @return list<string> ISO 8601 times of the failures (and logins in
     *                      flight) still inside the window: the account's when a
     *                      username is given, else the pool's, else the host's
     */
    public static function failuresWithin(string $host, ?string $username = null, ?string $pool = null): array
    {
        $host = self::normalise($host);
        if ($username !== null) {
            $key = self::accountKey($host, $username);
            $entries = $key === null ? [] : self::entries($key);
        } else {
            $entries = self::poolEntries($host, $pool);
        }

        return array_column($entries, 'at');
    }

    /** Forgets the host's counts, and that account's when given. */
    public static function reset(string $host, ?string $username = null): void
    {
        $host = self::normalise($host);
        try {
            foreach (array_keys(self::MAX_FAILURES_PER_POOL_PER_HOUR) as $pool) {
                Cache::forget(self::poolKey($host, $pool));
            }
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

    public static function normalise(string $host): string
    {
        return strtolower(trim($host));
    }

    private static function logRefusal(string $host, string $path, array $context, ?string $username): int
    {
        $pool = self::poolFor($path);
        $hostCount = count(self::poolEntries($host, null));
        $next = self::nextAttemptAt($host, $username, $pool);
        Log::warning(
            $next !== null
                ? 'Email: login recusado pelo servidor de email; limite por hora atingido, sem novas tentativas até à hora indicada.'
                : 'Email: login recusado pelo servidor de email.',
            $context + [
                'host' => $host,
                'path' => $path,
                'pool' => $pool,
                'account' => self::accountTag($username),
                'failures_last_hour' => $hostCount,
                'max_per_hour' => self::MAX_FAILURES_PER_HOST_PER_HOUR,
                'pool_failures_last_hour' => count(self::poolEntries($host, $pool)),
                'max_per_pool' => self::MAX_FAILURES_PER_POOL_PER_HOUR[$pool],
                'account_failures_last_hour' => $username ? count(self::failuresWithin($host, $username)) : null,
                'max_per_account' => self::MAX_FAILURES_PER_ACCOUNT_PER_HOUR,
                'next_attempt_at' => $next?->toIso8601String(),
            ]
        );

        return $hostCount;
    }

    /** The latest time a cap that applies stays full, or null. $settledOnly ignores fresh logins in flight. */
    private static function blockedUntil(string $host, ?string $username, ?string $pool, bool $settledOnly = false): ?Carbon
    {
        if ($host === '') {
            return null;
        }
        $limits = [];
        if ($pool === null) {
            $limits[] = [self::poolEntries($host, null), self::MAX_FAILURES_PER_HOST_PER_HOUR];
        } else {
            $limits[] = [self::poolEntries($host, $pool), self::MAX_FAILURES_PER_POOL_PER_HOUR[$pool]];
        }
        if (($account = self::accountKey($host, $username)) !== null) {
            $limits[] = [self::entries($account), self::MAX_FAILURES_PER_ACCOUNT_PER_HOUR];
        }

        $until = null;
        foreach ($limits as [$entries, $max]) {
            if ($settledOnly) {
                $entries = array_filter($entries, fn (array $e) => ! self::inFlight($e));
            }
            if (count($entries) < $max) {
                continue;
            }
            $times = array_column($entries, 'at');
            sort($times);
            // The (count - max + 1)-th oldest entry must leave the window first.
            $at = Carbon::parse($times[count($times) - $max])->addSeconds(self::WINDOW_SECONDS);
            $until = $until === null || $at->greaterThan($until) ? $at : $until;
        }

        return $until;
    }

    private static function inFlight(array $entry): bool
    {
        return $entry['flight'] && Carbon::parse($entry['at'])->greaterThan(now()->subSeconds(self::IN_FLIGHT_SECONDS));
    }

    /** @return list<string> the cache keys a login on this pool/account touches */
    private static function keysFor(string $host, string $pool, ?string $username): array
    {
        return array_values(array_filter([self::poolKey($host, $pool), self::accountKey($host, $username)]));
    }

    /** @return list<array{at: string, id: ?string, flight: bool}> one pool, or both (null) */
    private static function poolEntries(string $host, ?string $pool): array
    {
        $pools = $pool === null ? array_keys(self::MAX_FAILURES_PER_POOL_PER_HOUR) : [$pool];

        return array_merge(...array_map(fn (string $p) => self::entries(self::poolKey($host, $p)), $pools));
    }

    private static function poolKey(string $host, string $pool): string
    {
        return self::KEY_PREFIX . $host . ':' . $pool;
    }

    /** Null without a username: the login is the pool's only. */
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

    /** @return list<array{at: string, id: ?string, flight: bool}> the entries still inside the window */
    private static function entries(string $key): array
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
        $entries = [];
        foreach ($stored as $entry) {
            // A plain timestamp is a failure (the format before LF-100521).
            $entry = is_string($entry) ? ['at' => $entry, 'id' => null, 'flight' => false] : $entry;
            try {
                if (is_array($entry) && is_string($entry['at'] ?? null) && Carbon::parse($entry['at'])->greaterThan($floor)) {
                    $entries[] = ['at' => $entry['at'], 'id' => $entry['id'] ?? null, 'flight' => (bool) ($entry['flight'] ?? false)];
                }
            } catch (\Throwable) {
            }
        }

        return $entries;
    }

    private static function put(string $key, array $entries): void
    {
        try {
            Cache::put($key, $entries, self::WINDOW_SECONDS);
        } catch (\Throwable) {
            // a cache that is down cannot stop the email
        }
    }

    /** Serialises the read-modify-write; without a working lock it still runs. */
    private static function withLock(string $host, \Closure $work): mixed
    {
        try {
            return Cache::lock(self::KEY_PREFIX . $host . ':lock', 5)->block(3, $work);
        } catch (LockTimeoutException) {
            return $work();
        } catch (\Throwable) {
            return $work();
        }
    }
}
