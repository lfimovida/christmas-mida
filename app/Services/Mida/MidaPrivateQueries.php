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
    public static function run(#[SensitiveParameter] Closure $callback, ?Connection $connection = null): mixed
    {
        $connection ??= DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $connection->unsetEventDispatcher();
        $connection->disableQueryLog();

        try {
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
                1205 => 'Lock wait timeout exceeded; try restarting transaction',
                1213 => 'Deadlock found when trying to get lock',
                default => 'Não foi possível concluir o pedido da Mida. Tente novamente.',
            };

            if (in_array($code, [1205, 1213], true)) {
                throw new MidaPrivateQueryException($retryMessage, $code);
            }

            throw new RuntimeException($retryMessage, $code);
        } finally {
            if ($dispatcher) {
                $connection->setEventDispatcher($dispatcher);
            }
            if ($logging) {
                $connection->enableQueryLog();
            }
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
