<?php

namespace Tests\Unit;

use App\Services\Mida\MidaPrivateQueries;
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
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString(self::SECRET, (string) $exception);
            $this->assertSame($dispatcher, $connection->getEventDispatcher());
        }
    }
}
