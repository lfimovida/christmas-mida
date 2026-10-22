<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * LF-100521 (review round 3, NEW-1) — where MailLoginGuard (refusal counts,
 * logins in flight, credential versions) and MailCircuitBreaker (the 535 /
 * connection breaker) keep their state: a cache store of their own,
 * `mail_guard` (config/cache.php), on tables of their own
 * (`mail_guard_state`, `mail_guard_locks`).
 *
 * Why not the default cache: docker/entrypoint.sh runs `php artisan
 * cache:clear` at every container start, and that flushes the default store.
 * A redeploy during a mail incident (the usual fix) wiped every count, and the
 * restarted app could spend another 3 refusals on top of the 3 already in the
 * hour: 5 in a rolling hour, the ban. `cache:clear` and `optimize:clear` flush
 * only the default store; this one is only cleared by naming it
 * (`cache:clear mail_guard`), which nothing does.
 *
 * Atomic like before: the guard's per-host lock is this store's
 * DatabaseLock (a row in `mail_guard_locks`, taken by INSERT on its primary
 * key). Expired rows are deleted by mail-guard:prune (daily).
 *
 * Validation of #616: on the default connection every login (not only a
 * refusal) wrote inside whatever transaction the request had open (e.g. a
 * notification sent inside DB::beginTransaction): the guard's rows stayed
 * locked until that commit, so every other process's mail login waited on
 * InnoDB (up to innodb_lock_wait_timeout, not LOCK_WAIT_SECONDS), and a
 * rollback took a counted refusal with it. The store therefore runs on a
 * connection of its own, CONNECTION, a copy of the default one: its writes
 * commit at once.
 *
 * The tests use an array driver for this store (tests/TestCase.php) except
 * MailGuardStoreTest, which runs it on the real tables.
 */
final class MailGuardStore
{
    public const NAME = 'mail_guard';

    public const TABLE = 'mail_guard_state';

    public const LOCK_TABLE = 'mail_guard_locks';

    /** The store's own database connection (config/cache.php), defined at first use. */
    public const CONNECTION = 'mail_guard';

    public static function cache(): Repository
    {
        self::defineConnection();

        return Cache::store(self::NAME);
    }

    /** CONNECTION as a copy of the default connection, unless it is configured already. */
    public static function defineConnection(): void
    {
        if (config('database.connections.' . self::CONNECTION) !== null) {
            return;
        }
        $default = config('database.connections.' . config('database.default'));
        if (is_array($default)) {
            config(['database.connections.' . self::CONNECTION => $default]);
        }
    }

    /**
     * Deletes the rows whose time is over (a database cache store only drops
     * an expired row when that key is read again). Returns how many.
     */
    public static function prune(): int
    {
        if (config('cache.stores.' . self::NAME . '.driver') !== 'database') {
            return 0;
        }
        self::defineConnection();
        $connection = DB::connection(config('cache.stores.' . self::NAME . '.connection'));
        $now = now()->getTimestamp();

        return $connection->table(self::TABLE)->where('expiration', '<=', $now)->delete()
            + $connection->table(self::LOCK_TABLE)->where('expiration', '<=', $now)->delete();
    }
}
