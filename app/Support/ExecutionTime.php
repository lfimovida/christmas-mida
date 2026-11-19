<?php

namespace App\Support;

/**
 * Single place that sets PHP's max_execution_time (LF-100685).
 *
 * Prod's Dockerfile sets max_execution_time=0 for web too, so in a web request
 * these calls RESTRICT the request to N seconds (they do not raise anything);
 * that is kept exactly as before. In PHP CLI the limit is also 0, so a
 * set_time_limit(300) there starts a 300 s CPU clock that keeps running for the
 * rest of the process. Under `php artisan test` that clock killed the full
 * suite ~300 s after a test hit such a controller, in an unrelated test.
 * Hence: applied only in web requests, no-op in console and tests.
 * There is no queue worker (QUEUE_CONNECTION=sync): jobs dispatched from a web
 * request keep their limit; jobs run by the CLI scheduler lose it, which is
 * safe (the limit counts CPU, never stopped an I/O hang; HTTP timeouts,
 * withoutOverlapping and MeetingLock bound them).
 */
class ExecutionTime
{
    /** Set (or restart) the limit to $seconds; no-op outside web requests. */
    public static function extend(int $seconds): void
    {
        if (! static::isWebRequest()) {
            return;
        }

        static::apply($seconds);
    }

    /**
     * Restart the limit only when one is already set (max_execution_time > 0):
     * a long step that must not IMPOSE a limit where there is none, because
     * $seconds later the whole process would die in the middle of something
     * else (Marketing Studio image generation, LF-1558).
     */
    public static function extendExisting(int $seconds): void
    {
        if ((int) ini_get('max_execution_time') <= 0) {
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
