<?php

namespace App\Support;

/**
 * Single place that raises PHP's max_execution_time (LF-100685).
 *
 * Only a web request (Apache mod_php) has a time limit worth raising. In PHP
 * CLI the limit is 0 (none), so a set_time_limit(300) there does the opposite:
 * it starts a 300 s CPU clock that keeps running for the rest of the process.
 * Under `php artisan test` that clock killed the full suite ~300 s after a
 * test hit a controller that called set_time_limit(), in an unrelated test.
 * Queue workers and artisan commands are CLI too: their own protection is the
 * job `$timeout` / the operator, not the PHP clock.
 */
class ExecutionTime
{
    /** Raise (or restart) the limit to $seconds; no-op outside web requests. */
    public static function extend(int $seconds): void
    {
        if (! static::isWebRequest()) {
            return;
        }

        static::apply($seconds);
    }

    protected static function isWebRequest(): bool
    {
        return ! app()->runningInConsole() && ! app()->runningUnitTests();
    }

    /** The raw call, split out so the unit test can stub the "web" case. */
    protected static function apply(int $seconds): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }
}
