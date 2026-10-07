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
        } catch (QueryException) {
            throw new RuntimeException('Não foi possível concluir o pedido da Mida. Tente novamente.');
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
