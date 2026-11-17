<?php

namespace App\Logging;

use Throwable;

/**
 * LF-100153 — the clean stand-in RedactClientData puts in a log record in place
 * of an exception that carries client data (a QueryException and its chain).
 *
 * It is a real Throwable, so every handler treats it like the original: the
 * `sentry` channel still calls captureException (stack trace and grouping in
 * GlitchTip) and the file formatter writes the usual `[object] (…)` +
 * `[stacktrace]` + `[previous exception]` block. Only the message is new —
 * `[<original class>] <redacted message>` — while code, file, line and trace
 * are copied from the original, the trace without call arguments.
 */
class RedactedException extends \Exception
{
    public readonly string $originalClass;

    public static function from(Throwable $original, string $redactedMessage, ?self $previous): self
    {
        $replacement = new self('['.$original::class.'] '.$redactedMessage, 0, $previous);
        $replacement->originalClass = $original::class;
        // PDOException codes are SQLSTATE strings: kept as they are, like the original.
        $replacement->code = $original->getCode();
        $replacement->file = $original->getFile();
        $replacement->line = $original->getLine();

        // `trace` is private to \Exception, so only reflection can set it.
        $frames = array_map(static function (array $frame): array {
            unset($frame['args']);

            return $frame;
        }, $original->getTrace());
        (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($replacement, $frames);

        return $replacement;
    }
}
