<?php

namespace App\Services\Mida;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;

/** Private SQL must not become query-log entries, telemetry or exception bindings. */
final class MidaPrivateQueries
{
    private const GENERIC = 'Não foi possível concluir o pedido da Mida. Tente novamente.';

    /** Open current-read sections per PDO session (spl_object_id => depth). */
    private static array $currentReads = [];

    public static function run(#[SensitiveParameter] Closure $callback, ?Connection $connection = null): mixed
    {
        $connection ??= DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $connection->unsetEventDispatcher();
        $connection->disableQueryLog();
        $restore = [];
        $result = null;
        $failure = null;
        $cleanupFailure = null;

        try {
            try {
                $default = DB::connection();
                foreach ($connection === $default ? [$default] : [$default, $connection] as $session) {
                    $restore[] = self::beginCurrentReads($session);
                }
                $result = $callback();
            } catch (QueryException $exception) {
                $failure = self::redacted($exception);
            } catch (\Throwable $exception) {
                $failure = $exception;
            }
        } finally {
            // Every step runs even when an earlier one fails: the sessions
            // first (last opened first), then the instrumentation.
            foreach (array_reverse($restore) as $end) {
                try {
                    $end();
                } catch (\Throwable $exception) {
                    $cleanupFailure ??= $exception;
                }
            }
            try {
                if ($dispatcher) {
                    $connection->setEventDispatcher($dispatcher);
                }
            } finally {
                if ($logging) {
                    $connection->enableQueryLog();
                }
            }
        }
        if ($failure) {
            throw $failure;
        }
        if ($cleanupFailure) {
            // The session was retired with the caller's open transaction: a
            // successful result must not hide that its writes are gone.
            throw $cleanupFailure;
        }

        return $result;
    }

    /** Keep the driver code, never the SQL, bindings or previous exception. */
    private static function redacted(QueryException $exception): RuntimeException
    {
        // Callers can retain deadlock/lock-timeout retry policy without
        // making private query details observable.
        $driverCode = is_array($exception->errorInfo ?? null)
            ? ($exception->errorInfo[1] ?? $exception->getCode())
            : $exception->getCode();

        $code = is_numeric($driverCode) ? (int) $driverCode : 0;
        $retryMessage = match ($code) {
            1020 => 'Record has changed since last read; try restarting transaction',
            1205 => 'Lock wait timeout exceeded; try restarting transaction',
            1213 => 'Deadlock found when trying to get lock',
            default => self::GENERIC,
        };

        // 1020 (MariaDB snapshot isolation) is transaction-shaped like a
        // deadlock: only a caller that re-runs its whole transaction may
        // retry it. Keep the code so that caller can tell.
        if (in_array($code, [1020, 1205, 1213], true)) {
            return new MidaPrivateQueryException($retryMessage, $code);
        }

        return new RuntimeException($retryMessage, $code);
    }

    /**
     * Mida's private sections are serialized by advisory locks and read the
     * current rows with locking reads (FOR UPDATE), never the caller's
     * snapshot: that is how purged bytes and deleted rows stay gone inside an
     * older REPEATABLE READ transaction the caller already opened. MariaDB
     * >= 11.6.2 (innodb_snapshot_isolation=ON) refuses such a read with 1020
     * instead of returning the current row. That transaction is the caller's,
     * not ours to restart; its snapshot cannot move and its isolation level
     * cannot change once open. So for the length of this section only, the
     * session reads current rows as MySQL 8 does, then the value is restored.
     * Depth is per PDO session: only the outermost section restores it.
     *
     * Two statements per outermost section, never per row: one SET saves the
     * session value in a session variable and switches it off (MariaDB runs
     * the assignments left to right), the other puts the saved value back.
     */
    private static function beginCurrentReads(Connection $connection): Closure
    {
        if ($connection->getDriverName() !== 'mysql' || $connection->transactionLevel() < 1) {
            return static fn () => null;
        }
        $pdo = $connection->getPdo();
        $key = spl_object_id($pdo);
        if (isset(self::$currentReads[$key])) {
            self::$currentReads[$key]++;
        } else {
            try {
                $connection->statement('SET @mida_saved_snapshot_isolation = @@session.innodb_snapshot_isolation, SESSION innodb_snapshot_isolation = OFF');
            } catch (QueryException $exception) {
                // 1193 unknown variable: MySQL, whose locking reads are current.
                if ((int) ($exception->errorInfo[1] ?? 0) === 1193) {
                    return static fn () => null;
                }

                throw $exception;
            }
            self::$currentReads[$key] = 1;
        }

        // Holding $pdo keeps its object id from being reused meanwhile.
        return static function () use ($connection, $pdo, $key): void {
            if (--self::$currentReads[$key] > 0) {
                return;
            }
            try {
                // A reconnected session already starts with the server default.
                if ($connection->getRawPdo() === $pdo) {
                    $connection->statement('SET SESSION innodb_snapshot_isolation = @mida_saved_snapshot_isolation');
                }
            } catch (\Throwable) {
                // Never hand back a session that may still be OFF: retire it,
                // so the next use opens a new one with the server default.
                self::retire($connection);

                throw new RuntimeException(self::GENERIC);
            } finally {
                unset(self::$currentReads[$key]);
            }
        };
    }

    private static function retire(Connection $connection): void
    {
        try {
            $connection->disconnect();
        } finally {
            DB::purge($connection->getName());
        }
    }
}

/** QueryException-shaped failure retaining Laravel's deadlock retry contract. */
final class MidaPrivateQueryException extends QueryException
{
    public function __construct(string $safeMessage, int $code = 0)
    {
        parent::__construct('mysql', '[redacted]', [], new \PDOException($safeMessage, $code));
        $this->code = $code;
    }
}
