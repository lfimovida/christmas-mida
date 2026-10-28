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
    /** Open current-read sections per PDO session: [depth, value to restore]. */
    private static array $currentReads = [];

    public static function run(#[SensitiveParameter] Closure $callback, ?Connection $connection = null): mixed
    {
        $connection ??= DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $connection->unsetEventDispatcher();
        $connection->disableQueryLog();
        $restore = [];

        try {
            $default = DB::connection();
            foreach ($connection === $default ? [$default] : [$default, $connection] as $session) {
                $restore[] = self::beginCurrentReads($session);
            }

            return $callback();
        } catch (QueryException $exception) {
            // Keep the driver error code (not SQL, bindings or the previous
            // exception) so callers can retain deadlock/lock-timeout retry
            // policy without making private query details observable.
            $driverCode = is_array($exception->errorInfo ?? null)
                ? ($exception->errorInfo[1] ?? $exception->getCode())
                : $exception->getCode();

            $code = is_numeric($driverCode) ? (int) $driverCode : 0;
            $retryMessage = match ($code) {
                1020 => 'Record has changed since last read; try restarting transaction',
                1205 => 'Lock wait timeout exceeded; try restarting transaction',
                1213 => 'Deadlock found when trying to get lock',
                default => 'Não foi possível concluir o pedido da Mida. Tente novamente.',
            };

            // 1020 (MariaDB snapshot isolation) is transaction-shaped like a
            // deadlock: only a caller that re-runs its whole transaction may
            // retry it. Keep the code so that caller can tell.
            if (in_array($code, [1020, 1205, 1213], true)) {
                throw new MidaPrivateQueryException($retryMessage, $code);
            }

            throw new RuntimeException($retryMessage, $code);
        } finally {
            foreach (array_reverse($restore) as $end) {
                $end();
            }
            if ($dispatcher) {
                $connection->setEventDispatcher($dispatcher);
            }
            if ($logging) {
                $connection->enableQueryLog();
            }
        }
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
                $value = $connection->selectOne('SELECT @@session.innodb_snapshot_isolation AS value')->value ?? null;
            } catch (QueryException) {
                // MySQL has no such variable: its locking reads are current reads.
                return static fn () => null;
            }
            if ((int) $value !== 1) {
                return static fn () => null;
            }
            $connection->statement('SET SESSION innodb_snapshot_isolation = OFF');
            self::$currentReads[$key] = 1;
        }

        return static function () use ($connection, $pdo, $key): void {
            if (--self::$currentReads[$key] > 0) {
                return;
            }
            unset(self::$currentReads[$key]);
            // A reconnected session already starts with the server default.
            if ($connection->getRawPdo() === $pdo) {
                $connection->statement('SET SESSION innodb_snapshot_isolation = ON');
            }
        };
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
