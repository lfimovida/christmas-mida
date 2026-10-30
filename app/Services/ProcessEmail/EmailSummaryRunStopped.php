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

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Resumo interrompido.');
    }
}
