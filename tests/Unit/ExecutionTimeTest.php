<?php

namespace Tests\Unit;

use App\Support\ExecutionTime;
use Tests\TestCase;

class ExecutionTimeTest extends TestCase
{
    public function test_it_is_a_no_op_in_the_test_process(): void
    {
        ExecutionTime::extend(300);

        $this->assertSame('0', ini_get('max_execution_time'));
    }

    public function test_it_raises_the_limit_when_it_is_a_web_request(): void
    {
        FakeWebExecutionTime::$calls = [];

        FakeWebExecutionTime::extend(300);

        $this->assertSame([300], FakeWebExecutionTime::$calls);
    }

    /** LF-1558: with no limit (0 = CLI, tests, prod web) extendExisting never imposes one. */
    public function test_extend_existing_does_not_impose_a_limit_where_there_is_none(): void
    {
        $this->assertSame('0', ini_get('max_execution_time'));
        FakeWebExecutionTime::$calls = [];

        FakeWebExecutionTime::extendExisting(300);

        $this->assertSame([], FakeWebExecutionTime::$calls);
    }

    /** LF-1558: with a limit already running it restarts it, web or not. */
    public function test_extend_existing_restarts_a_limit_that_is_already_set(): void
    {
        $before = ini_get('max_execution_time');
        ini_set('max_execution_time', '30');
        FakeWebExecutionTime::$calls = [];
        try {
            FakeWebExecutionTime::extendExisting(300);
        } finally {
            ini_set('max_execution_time', $before);
        }

        $this->assertSame([300], FakeWebExecutionTime::$calls);
    }
}

class FakeWebExecutionTime extends ExecutionTime
{
    public static array $calls = [];

    protected static function isWebRequest(): bool
    {
        return true;
    }

    protected static function apply(int $seconds): void
    {
        self::$calls[] = $seconds;
    }
}
