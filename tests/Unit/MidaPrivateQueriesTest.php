<?php

namespace Tests\Unit;

use App\Services\Mida\MidaPrivateQueries;
use App\Services\Mida\MidaPrivateQueryException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class MidaPrivateQueriesTest extends TestCase
{
    private const SECRET = 'CUSTOMER_SECRET_MARKER_F01_847291';

    public function test_private_sql_does_not_dispatch_bindings_or_enter_query_log(): void
    {
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $isolated = clone $dispatcher;
        $events = [];
        $isolated->listen(QueryExecuted::class, function ($query) use (&$events) {
            $events[] = $query->bindings;
        });
        $connection->setEventDispatcher($isolated);
        $connection->enableQueryLog();
        $before = $connection->getQueryLog();
        try {
            $result = MidaPrivateQueries::run(fn () => $connection->selectOne('SELECT ? AS synthetic', [self::SECRET]));
            $this->assertSame(self::SECRET, $result->synthetic);
            $this->assertSame([], $events);
            $this->assertSame($before, $connection->getQueryLog());
            $this->assertSame($isolated, $connection->getEventDispatcher());
            $this->assertTrue($connection->logging());
        } finally {
            $connection->setEventDispatcher($dispatcher);
            if (! $logging) {
                $connection->disableQueryLog();
            }
        }
    }

    public function test_query_exception_is_consumed_without_private_bindings_or_previous_exception(): void
    {
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        try {
            MidaPrivateQueries::run(function () {
                throw new QueryException('mysql', 'SELECT ?', [self::SECRET], new PDOException(self::SECRET));
            });
            $this->fail('Expected a normalized failure.');
        } catch (RuntimeException $exception) {
            $this->assertInstanceOf(RuntimeException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString(self::SECRET, (string) $exception);
            $this->assertSame($dispatcher, $connection->getEventDispatcher());
        }
    }

    public function test_deadlock_code_and_safe_message_preserve_laravel_concurrency_detection(): void
    {
        try {
            MidaPrivateQueries::run(function () {
                throw new QueryException('mysql', 'UPDATE customers SET note = ?', [self::SECRET], new PDOException('Deadlock found when trying to get lock', 1213));
            });
            $this->fail('Expected a normalized failure.');
        } catch (MidaPrivateQueryException $exception) {
            $this->assertInstanceOf(QueryException::class, $exception);
            $this->assertSame(1213, $exception->getCode());
            $this->assertStringContainsString('Deadlock found when trying to get lock', $exception->getMessage());
            $this->assertStringNotContainsString(self::SECRET, (string) $exception);
            $this->assertStringNotContainsString(self::SECRET, (string) $exception->getPrevious()?->getMessage());
        }
    }

    public function test_laravel_transaction_retries_a_sanitized_deadlock(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $attempts = 0;
        $result = DB::transaction(function () use (&$attempts) {
            return MidaPrivateQueries::run(function () use (&$attempts) {
                if (++$attempts === 1) {
                    throw new QueryException('mysql', 'UPDATE synthetic SET note = ?', [self::SECRET], new PDOException('Deadlock found when trying to get lock', 1213));
                }

                return 'retried';
            });
        }, 3);
        $this->assertSame(2, $attempts);
        $this->assertSame('retried', $result);
        $this->assertSame(0, DB::transactionLevel());
    }
}
