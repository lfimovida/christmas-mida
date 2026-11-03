<?php

namespace App\Services\ProcessEmail;

use RuntimeException;

/**
 * #787 review HIGH-1 — a batch summary stopped before its next request to the
 * model: the summary row is gone (a purge, e.g. a consent withdrawal) or a
 * process it reads no longer allows AI processing. Never caught as «a failed
 * batch»: the whole run ends, nothing more is sent and nothing is written back.
 *
 * The reason is a fixed category for the log line, never email content.
 */
final class EmailSummaryRunStopped extends RuntimeException
{
    public const GONE = 'gone';

    public const CONSENT = 'consent_withdrawn';

    /** #787 re-review R4 — the requester can no longer read a process (or the mailbox). */
    public const ACCESS = 'access_lost';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Resumo interrompido.');
    }

    /** The stop inside $e, when an adapter or HTTP client wrapped it. */
    public static function in(\Throwable $e): ?self
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return $cause;
            }
        }

        return null;
    }
}
