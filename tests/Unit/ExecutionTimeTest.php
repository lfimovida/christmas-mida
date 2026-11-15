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
