<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * LF-100519 — the cap on failed logins against a mail host.
 *
 * The platform SMTP, the managers' SMTP (Mail::build), the IMAP poller, the
 * on-demand reads and the «ligar caixa» test all log in to the same host
 * from the same shared IP: this guard counts every login in the shared
 * cache, and a login that could go over a cap is not even tried until the
 * oldest failure leaves the window.
 *
 * History, short: on 08/10 the host's fail2ban/csf banned our shared IP at
 * the 5th failed login in an hour, so the caps were set at 1 (platform) + 2
 * (managers) = 3 an hour, 1 per account. 1 per account locked a manager out
 * for an hour after one typo, her retry with the right password never
 * reaching the server. The caps are now config (config/mail_login_guard.php,
 * MAIL_LOGIN_* env). Defaults 2 per account, 1 platform, 3 mailboxes: one
 * typo no longer locks her out, one manager's 2 refusals leave the others a
 * slot (mailboxes > per account), and the host total stays at 4 an hour,
 * below the ban whether or not the host whitelists us (mida-meet's IMAP, dev
 * only and off by default, would make it 5).
 * Higher caps only by env, once the host confirms the whitelist in writing
 * for the production and the dev server IPs.
 *
 * LF-100521 — the counts, all over the same rolling window
 * (windowSeconds(), default 1 hour), per host:
 *
 *  - two POOLS, so that one side cannot spend the other's budget:
 *    · POOL_PLATFORM, the configured mailers (MAIL_HOST / MAIL_USERNAME):
 *      maxPerPool(platform) failed logins (default 1);
 *    · POOL_MAILBOXES, every manager's own SMTP and IMAP (and «ligar caixa»):
 *      maxPerPool(mailboxes) (default 3), shared by all managers.
 *    A manager's wrong password therefore never stops the platform mail
 *    (client emails, reminders), however many mailboxes are stale.
 *  - per ACCOUNT: maxPerAccount() (default 2). One stale mailbox takes part
 *    of the managers' pool and the other managers keep working. A manager's
 *    account is host + username + the VERSION of her stored credentials (a
 *    random token in this cache, renewed by credentialsChanged() when she
 *    links the mailbox again; never derived from the password): a new
 *    password starts a new count, while the old one stays capped. SMTP and
 *    IMAP share it. «ligar caixa» tests a password that is not stored yet
 *    under the LINK version of the stored one (withNewCredentials()): never
 *    blocked by the stored password's refusals, and capped per account
 *    itself, so retyping a wrong password spends at most maxPerAccount() of
 *    the managers' pool per stored version.
 *    The platform's account is host + username (its password is config).
 *  - the HOST as a whole: maxPerHost(), always the sum of the pools (never
 *    configured on its own, so it cannot drift from them).
 *
 * Reserve before login: under the per-host lock, a login takes a slot in its
 * pool and its account BEFORE it talks to the server; success gives the slot
 * back, a refusal keeps it as the failure. Logins in flight thus count against
 * the caps, and N parallel Apache workers (QUEUE_CONNECTION=sync) cannot all
 * pass the check and all fail. Without the lock no login is tried (fail
 * closed). A login that finds a cap full only because of logins still in
 * flight waits for them (up to WAIT_SECONDS, wall clock), then gives up with
 * REASON_BUSY, logged as an error. A reused connection needs no login.
 *
 * A slot still in flight after IN_FLIGHT_SECONDS is a process that died
 * mid-login (a deploy restart, a killed worker):
 *  - in the managers' pool it counts as a failure for the rest of the window;
 *  - in the platform pool it is released, so one dead process never stops
 *    the platform mail for the window; it still counts against the host as a
 *    whole (maxPerHost()), which both pools check.
 *
 * Worst case in a window from this app: maxPerHost() failed logins, in flight
 * included. mida-meet (tools/mida-meet) keeps its own count from the same IP.
 *
 * Before LF-100521 there was a single count per host with a cap of 2 and the
 * check came after the login: since MAIL_HOST is the managers' host
 * (mail.lfimovida.pt), one manager's wrong password held back all platform
 * mail for up to an hour.
 *
 * State: in MailGuardStore (a store and tables of its own), which the
 * `cache:clear` at container start does not touch (review round 3, NEW-1).
 *
 * Known limits: host and username are compared as trimmed lowercase strings
 * (a bare local part and the full address are two accounts; two spellings of
 * one host are two hosts). The cache keys and the log tag carry an unsalted
 * sha256 of the username: pseudonymous, not anonymous.
 */
final class MailLoginGuard
{
    public const POOL_PLATFORM = 'platform';

    public const POOL_MAILBOXES = 'mailboxes';

    /** @var list<string> */
    public const POOLS = [self::POOL_PLATFORM, self::POOL_MAILBOXES];

    /** Upper bounds on the configured caps, so no env value switches the guard off in practice. */
    public const CEILING_PER_ACCOUNT = 20;

    public const CEILING_PER_POOL = 50;

    public const CEILING_WINDOW_SECONDS = 86400;

    /** How long (wall clock) a login waits for the logins in flight before giving up. */
    public const WAIT_SECONDS = 10;

    /** A slot still in flight after this long is a login that never came back. */
    public const IN_FLIGHT_SECONDS = 120;

    private const WAIT_STEP_MS = 250;

    private const MAX_TRIES = 40; // WAIT_SECONDS / WAIT_STEP_MS, for a clock that does not move (tests)

    /** How long one reservation try waits for the per-host lock. */
    private const LOCK_WAIT_SECONDS = 1;

    /**
     * How long a held lock lasts. Review round 6: at 5 s a database stall
     * inside the read-modify-write let a second process in, and the host could
     * reach 4. A holder that dies keeps the others waiting (busy) up to this.
     */
    private const LOCK_TTL_SECONDS = 60;

    private const NO_LOCK = "\0no-lock";

    /** How long a credential version is kept (renewed at every link); mail-guard:prune deletes it after. */
    private const VERSION_DAYS = 400;

    /** The reason recorded on a send or a read that was not attempted. */
    public const REASON = 'limite de logins falhados no servidor de email atingido';

    /** Not attempted: other logins stayed in flight (or the lock stayed taken) for WAIT_SECONDS. */
    public const REASON_BUSY = 'servidor de email ocupado com outros logins; tente de novo dentro de instantes';

    public const KEY_PREFIX = 'mail:login-failures:';

    /** @var array<string, list<string>> slot id => the cache keys it was written to */
    private static array $slots = [];

    /** @var array<string, string> username => the version of a password being tested, not stored yet */
    private static array $pending = [];

    private static bool $lastDenialBusy = false;

    /** Failed logins per account (and, for a manager, per version of her credentials) in the window. */
    public static function maxPerAccount(): int
    {
        return min(self::CEILING_PER_ACCOUNT, max(1, (int) config('mail_login_guard.max_failures_per_account', 2)));
    }

    /** Failed logins per pool on one host in the window. */
    public static function maxPerPool(string $pool): int
    {
        return min(self::CEILING_PER_POOL, max(1, (int) ($pool === self::POOL_PLATFORM
            ? config('mail_login_guard.max_failures_platform', 1)
            : config('mail_login_guard.max_failures_mailboxes', 3))));
    }

    /** What this app can cost the host in the window: always the sum of the pools, never configured. */
    public static function maxPerHost(): int
    {
        return array_sum(array_map(fn (string $pool) => self::maxPerPool($pool), self::POOLS));
    }

    /** The rolling window, in seconds. */
    public static function windowSeconds(): int
    {
        return min(self::CEILING_WINDOW_SECONDS, max(1, (int) config('mail_login_guard.window_seconds', 3600)));
    }

    /** The pool a login path belongs to: the managers' SMTP and IMAP, or the platform. */
    public static function poolFor(string $path): string
    {
        return in_array($path, ['imap', 'smtp:mailbox'], true) ? self::POOL_MAILBOXES : self::POOL_PLATFORM;
    }

    /**
     * The manager linked her mailbox with a (new) password: her account
     * starts a new count. The old version's refusals stay with the old version.
     */
    public static function credentialsChanged(string $username): void
    {
        if (($username = self::normalise($username)) === '') {
            return;
        }
        try {
            MailGuardStore::cache()->put(self::versionKey($username), (string) Str::uuid(), now()->addDays(self::VERSION_DAYS));
        } catch (\Throwable) {
        }
    }

    /**
     * Runs $work (the «ligar caixa» test) with a password that is not stored
     * yet: its logins count under the LINK version of the stored one
     * ('link:' + version), so the refusals of the stored password do not
     * block it. Review round 3, NEW-2: that link version has the same
     * per-account cap, so a manager retyping a wrong password spends at most
     * maxPerAccount() of the managers' pool per stored version; the next test
     * waits for the window (or for a successful link, which renews the version).
     */
    public static function withNewCredentials(string $username, \Closure $work): mixed
    {
        $username = self::normalise($username);
        $previous = self::$pending[$username] ?? null;
        self::$pending[$username] = 'link:' . self::storedVersion($username);
        try {
            return $work();
        } finally {
            if ($previous === null) {
                unset(self::$pending[$username]);
            } else {
                self::$pending[$username] = $previous;
            }
        }
    }

    /**
     * Takes a slot for a login BEFORE it is attempted. Returns the slot's id,
     * to hand to released() or refused(), or null when the login must not be
     * tried: a cap is full of failures (REASON), or it stayed full of logins in
     * flight, or the lock stayed taken, for WAIT_SECONDS (REASON_BUSY, see
     * lastDenialWasBusy()). '' when there is no host (array/log): nothing to count.
     */
    public static function reserve(string $host, string $path, ?string $username = null): ?string
    {
        self::$lastDenialBusy = false;
        if (($host = self::normalise($host)) === '') {
            return '';
        }
        $pool = self::poolFor($path);
        $keys = self::keysFor($host, $pool, $username);
        $id = (string) Str::uuid();
        $deadline = now()->addSeconds(self::WAIT_SECONDS);
        $verdict = self::NO_LOCK;

        for ($try = 1; ; $try++) {
            $verdict = self::withLock($host, self::LOCK_WAIT_SECONDS, function () use ($host, $pool, $username, $keys, $id): string {
                if (self::blockedUntil($host, $username, $pool, settledOnly: true) !== null) {
                    return 'full';
                }
                if (self::blockedUntil($host, $username, $pool) !== null) {
                    return 'wait';
                }
                // Review round 8: a slot that is not stored is not a slot. Every
                // key is read first (an unreadable one refuses, fail closed) and
                // a write that fails takes back the ones already written: a
                // login that goes ahead without its slot would be refused
                // without being counted.
                $read = [];
                foreach ($keys as $key) {
                    $read[$key] = self::entries($key);
                    if (self::isUnread($read[$key])) {
                        return 'full';
                    }
                }
                $written = [];
                foreach ($keys as $key) {
                    if (! self::put($key, [...$read[$key], ['at' => now()->toIso8601String(), 'id' => $id, 'flight' => true, 'pool' => $pool]])) {
                        foreach ($written as $done) {
                            self::put($done, $read[$done]);
                        }
                        Log::error('Email: login não tentado; o estado dos logins não ficou gravado.', ['host' => $host, 'pool' => $pool]);

                        return 'full';
                    }
                    $written[] = $key;
                }

                return 'ok';
            });

            if ($verdict === 'ok') {
                self::$slots[$id] = $keys;

                return $id;
            }
            if ($verdict === 'full') {
                return null;
            }
            if ($try > self::MAX_TRIES || ! now()->lessThan($deadline)) {
                break;
            }
            Sleep::usleep(self::WAIT_STEP_MS * 1000);
        }

        self::$lastDenialBusy = true;
        Log::error('Email: login não tentado; o servidor de email continuou ocupado durante ' . self::WAIT_SECONDS . ' s.', [
            'host' => $host,
            'pool' => $pool,
            'account' => self::accountTag($username),
            'cause' => $verdict === self::NO_LOCK ? 'lock' : 'in_flight',
            'in_flight' => count(array_filter(self::poolEntries($host, $pool), fn (array $e) => self::isFreshInFlight($e))),
            'max_per_pool' => self::maxPerPool($pool),
        ]);

        return null;
    }

    /** Whether the last reserve() that returned null gave up waiting (REASON_BUSY) rather than finding a cap full. */
    public static function lastDenialWasBusy(): bool
    {
        return self::$lastDenialBusy;
    }

    /** The reason for the last reserve() that returned null. */
    public static function lastDenialReason(): string
    {
        return self::$lastDenialBusy ? self::REASON_BUSY : self::REASON;
    }

    /** The login went through (or failed without a refusal): the slot is given back. */
    public static function released(string $host, ?string $id, string $path, ?string $username = null): void
    {
        if (($host = self::normalise($host)) === '' || ! $id) {
            return;
        }
        $keys = self::$slots[$id] ?? self::keysFor($host, self::poolFor($path), $username);
        unset(self::$slots[$id]);
        $done = self::withLock($host, 3, function () use ($keys, $id): bool {
            foreach ($keys as $key) {
                self::put($key, array_values(array_filter(self::entries($key), fn (array $e) => $e['id'] !== $id)));
            }

            return true;
        });
        if ($done === self::NO_LOCK) {
            // Never written without the lock (a lost update could drop someone
            // else's slot): this one stays in flight and expires as described above.
            Log::warning('Email: slot de login não devolvido (lock indisponível); expira sozinho.', ['host' => $host, 'path' => $path]);
        }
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
        $keys = self::$slots[$id] ?? self::keysFor($host, self::poolFor($path), $username);
        unset(self::$slots[$id]);
        $done = self::withLock($host, 3, function () use ($keys, $id): bool {
            foreach ($keys as $key) {
                // The hour starts at the refusal, as the server counts it, not
                // at reserve(): a slow refusal (up to the 15/30 s timeouts)
                // stamped at reserve() would leave the guard's hour early and
                // let 3 more in while the server still sees the first 3.
                self::put($key, array_map(fn (array $e) => $e['id'] === $id ? ['flight' => false, 'at' => now()->toIso8601String()] + $e : $e, self::entries($key)));
            }

            return true;
        });
        if ($done === self::NO_LOCK) {
            Log::error('Email: login recusado registado só como em curso (lock indisponível).', ['host' => $host, 'path' => $path]);
        }

        return self::logRefusal($host, $path, $context, $username);
    }

    /**
     * A refused login that had no slot. LoginGuardTransport logs in only
     * through reserve() (reconnects included), so this is a backstop.
     *
     * @return int failures and logins in flight against the host in the last hour
     */
    public static function recordFailure(string $host, string $path, array $context = [], ?string $username = null): int
    {
        if (($host = self::normalise($host)) === '') {
            return 0;
        }
        $pool = self::poolFor($path);
        $keys = self::keysFor($host, $pool, $username);
        $done = self::withLock($host, 3, function () use ($keys, $pool): bool {
            foreach ($keys as $key) {
                self::put($key, [...self::entries($key), ['at' => now()->toIso8601String(), 'id' => null, 'flight' => false, 'pool' => $pool]]);
            }

            return true;
        });
        if ($done === self::NO_LOCK) {
            Log::error('Email: login recusado NÃO contado (lock indisponível).', ['host' => $host, 'path' => $path]);
        }

        return self::logRefusal($host, $path, $context, $username);
    }

    /**
     * May a login be attempted right now? With a pool, checks that pool (and
     * the account, when given); without one, whether the host as a whole
     * still has budget (maxPerHost()). Logins in flight do
     * not make it false: the login waits for them in reserve().
     */
    public static function allows(string $host, ?string $username = null, ?string $pool = null): bool
    {
        return self::blockedUntil(self::normalise($host), $username, $pool, settledOnly: true) === null;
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
            'busy' => self::$lastDenialBusy,
            'next_attempt_at' => self::nextAttemptAt($host, $username, $pool)?->toIso8601String(),
        ]);
    }

    /**
     * When a login may be tried again (the latest of the caps that apply), or
     * null when nothing blocks. A login in flight blocks until it returns, at
     * most IN_FLIGHT_SECONDS: a short wait, never the hour.
     */
    public static function nextAttemptAt(string $host, ?string $username = null, ?string $pool = null): ?Carbon
    {
        return self::blockedUntil(self::normalise($host), $username, $pool);
    }

    /**
     * @return list<string> ISO 8601 times of the failures (and logins in
     *                      flight) still inside the window: the account's when a
     *                      username is given (a manager's, current version,
     *                      unless $pool is the platform's), else the pool's,
     *                      else the host's
     */
    public static function failuresWithin(string $host, ?string $username = null, ?string $pool = null): array
    {
        $host = self::normalise($host);
        if ($username !== null) {
            $key = self::accountKey($host, $username, $pool ?? self::POOL_MAILBOXES);
            $entries = $key === null ? [] : self::entries($key);
        } else {
            $entries = self::poolEntries($host, $pool);
        }

        return array_column($entries, 'at');
    }

    /**
     * How many logins of this account the server itself refused in the window
     * (logins in flight not included): for a manager, the current version of
     * her credentials (the link version inside withNewCredentials()). Lets
     * «ligar caixa» tell a refused password apart from a pool that other
     * managers filled.
     */
    public static function refusalsWithin(string $host, string $username, string $pool = self::POOL_MAILBOXES): int
    {
        $key = self::accountKey(self::normalise($host), $username, $pool);

        // An unreadable store answers with placeholder entries (fail closed):
        // they are not refusals by the server.
        return $key === null ? 0 : count(array_filter(self::entries($key), fn (array $e) => ! $e['flight'] && empty($e['unread'])));
    }

    /** Forgets the host's counts, and that account's (both pools, current version) when given. */
    public static function reset(string $host, ?string $username = null): void
    {
        $host = self::normalise($host);
        try {
            foreach (self::POOLS as $pool) {
                MailGuardStore::cache()->forget(self::poolKey($host, $pool));
                if (($account = self::accountKey($host, $username, $pool)) !== null) {
                    MailGuardStore::cache()->forget($account);
                }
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
                'max_per_hour' => self::maxPerHost(),
                'pool_failures_last_hour' => count(self::poolEntries($host, $pool)),
                'max_per_pool' => self::maxPerPool($pool),
                'account_failures_last_hour' => $username ? count(self::failuresWithin($host, $username, $pool)) : null,
                'max_per_account' => self::maxPerAccount(),
                'next_attempt_at' => $next?->toIso8601String(),
            ]
        );

        return $hostCount;
    }

    /**
     * The latest time a cap that applies stays full, or null. Each entry
     * frees its place when it expires: a failure after the hour, a login in
     * flight when it returns (at most IN_FLIGHT_SECONDS). $settledOnly ignores
     * fresh logins in flight.
     */
    private static function blockedUntil(string $host, ?string $username, ?string $pool, bool $settledOnly = false): ?Carbon
    {
        if ($host === '') {
            return null;
        }
        $live = fn (array $entries) => array_values(array_filter($entries, fn (array $e) => ! self::isStalePlatform($e)));
        $limits = [];
        if ($pool === self::POOL_PLATFORM) {
            // A dead platform login is released here (it stays in the host's count below).
            $limits[] = [$live(self::poolEntries($host, $pool)), self::maxPerPool($pool)];
            // ...and the host total holds for the platform too, dead logins
            // included (André 20/10). The managers take at most their pool,
            // so this only bites when dead platform logins already filled the
            // host: without it, killed logins that were really refused would
            // let the host go over maxPerHost() in the window.
            $limits[] = [self::poolEntries($host, null), self::maxPerHost()];
        } else {
            if ($pool !== null) {
                $limits[] = [self::poolEntries($host, $pool), self::maxPerPool($pool)];
            }
            $limits[] = [self::poolEntries($host, null), self::maxPerHost()];
        }
        if (($account = self::accountKey($host, $username, $pool ?? self::POOL_MAILBOXES)) !== null) {
            $limits[] = [$live(self::entries($account)), self::maxPerAccount()];
        }

        $until = null;
        foreach ($limits as [$entries, $max]) {
            if ($settledOnly) {
                $entries = array_filter($entries, fn (array $e) => ! self::isFreshInFlight($e));
            }
            if (count($entries) < $max) {
                continue;
            }
            $expiries = array_map(fn (array $e) => Carbon::parse($e['at'])->addSeconds(self::isFreshInFlight($e) ? self::IN_FLIGHT_SECONDS : self::windowSeconds()), array_values($entries));
            usort($expiries, fn (Carbon $a, Carbon $b) => $a <=> $b);
            // The cap opens when count - max + 1 entries have expired.
            $at = $expiries[count($expiries) - $max];
            $until = $until === null || $at->greaterThan($until) ? $at : $until;
        }

        return $until;
    }

    private static function isFreshInFlight(array $entry): bool
    {
        return $entry['flight'] && Carbon::parse($entry['at'])->greaterThan(now()->subSeconds(self::IN_FLIGHT_SECONDS));
    }

    /** A platform login that never came back (process killed mid-login). */
    private static function isStalePlatform(array $entry): bool
    {
        return $entry['flight'] && $entry['pool'] === self::POOL_PLATFORM && ! self::isFreshInFlight($entry);
    }

    /** @return list<string> the cache keys a login on this pool/account touches */
    private static function keysFor(string $host, string $pool, ?string $username): array
    {
        return array_values(array_filter([self::poolKey($host, $pool), self::accountKey($host, $username, $pool)]));
    }

    /** @return list<array{at: string, id: ?string, flight: bool, pool: string}> one pool, or both (null) */
    private static function poolEntries(string $host, ?string $pool): array
    {
        $pools = $pool === null ? self::POOLS : [$pool];

        return array_merge(...array_map(fn (string $p) => self::entries(self::poolKey($host, $p), $p), $pools));
    }

    private static function poolKey(string $host, string $pool): string
    {
        return self::KEY_PREFIX . $host . ':' . $pool;
    }

    /**
     * Null without a username: the login is the pool's only. A manager's
     * account carries the version of her credentials; the platform's does not.
     */
    private static function accountKey(string $host, ?string $username, string $pool): ?string
    {
        $username = self::normalise((string) $username);
        if ($host === '' || $username === '') {
            return null;
        }
        $key = self::KEY_PREFIX . $host . ':account:' . hash('sha256', $username);

        return $pool === self::POOL_PLATFORM ? $key : $key . ':v:' . self::credentialVersion($username);
    }

    private static function credentialVersion(string $username): string
    {
        return self::$pending[$username] ?? self::storedVersion($username);
    }

    private static function storedVersion(string $username): string
    {
        try {
            return (string) (MailGuardStore::cache()->get(self::versionKey($username)) ?? '0');
        } catch (\Throwable) {
            return '0';
        }
    }

    private static function versionKey(string $username): string
    {
        return self::KEY_PREFIX . 'credentials:' . hash('sha256', $username);
    }

    /** A short, stable tag of the account for the logs (never the address). */
    private static function accountTag(?string $username): ?string
    {
        $username = self::normalise((string) $username);

        return $username === '' ? null : substr(hash('sha256', $username), 0, 12);
    }

    /** @return list<array{at: string, id: ?string, flight: bool, pool: string}> the entries still inside the window */
    private static function entries(string $key, string $pool = self::POOL_MAILBOXES): array
    {
        try {
            $stored = MailGuardStore::cache()->get($key, []);
        } catch (\Throwable $e) {
            // Review round 6: fail closed. A store that cannot be read counts
            // as full, as a lock that cannot be taken already does: no count,
            // no login. The entries are marked `unread`: put() never writes a
            // key read this way (round 7 review: writing them back erased the
            // real logins in flight, and a refusal 5 s later went uncounted).
            Log::error('Email: estado dos logins ilegível; logins suspensos.', ['exception' => get_class($e)]);

            return array_fill(0, self::maxPerHost(), ['at' => now()->toIso8601String(), 'id' => null, 'flight' => false, 'pool' => $pool, 'unread' => true]);
        }
        if (! is_array($stored)) {
            return [];
        }
        $floor = now()->subSeconds(self::windowSeconds());
        $entries = [];
        foreach ($stored as $entry) {
            // A plain timestamp is a failure (the format before LF-100521).
            $entry = is_string($entry) ? ['at' => $entry] : $entry;
            try {
                if (is_array($entry) && is_string($entry['at'] ?? null) && Carbon::parse($entry['at'])->greaterThan($floor)) {
                    $entries[] = [
                        'at' => $entry['at'],
                        'id' => $entry['id'] ?? null,
                        'flight' => (bool) ($entry['flight'] ?? false),
                        'pool' => (string) ($entry['pool'] ?? $pool),
                    ];
                }
            } catch (\Throwable) {
            }
        }

        return $entries;
    }

    /** Whether these entries are the fail-closed stand-in for a key that could not be read. */
    private static function isUnread(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (! empty($entry['unread'])) {
                return true;
            }
        }

        return false;
    }

    /** False when nothing was written: the key was unreadable, or the write failed. */
    private static function put(string $key, array $entries): bool
    {
        if (self::isUnread($entries)) {
            // The read of this key failed: what we hold is not its state.
            return false;
        }
        try {
            return MailGuardStore::cache()->put($key, $entries, self::windowSeconds()) !== false;
        } catch (\Throwable $e) {
            Log::error('Email: estado dos logins não gravado.', ['exception' => get_class($e)]);

            return false;
        }
    }

    /**
     * Serialises the read-modify-write. Without the lock (timeout, or a cache
     * that throws) $work does NOT run and NO_LOCK comes back: reserve() then
     * keeps waiting and, past WAIT_SECONDS, no login is tried (fail closed).
     */
    private static function withLock(string $host, int $seconds, \Closure $work): mixed
    {
        try {
            return MailGuardStore::cache()->lock(self::KEY_PREFIX . $host . ':lock', self::LOCK_TTL_SECONDS)->block($seconds, $work);
        } catch (LockTimeoutException) {
            return self::NO_LOCK;
        } catch (\Throwable $e) {
            Log::error('Email: lock dos logins indisponível.', ['exception' => get_class($e)]);

            return self::NO_LOCK;
        }
    }
}
