<?php

namespace App\Mail\Transport;

use App\Support\MailLoginGuard;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * LF-100519 — the send was not attempted: the host already refused
 * MailLoginGuard::MAX_FAILURES_PER_ACCOUNT_PER_HOUR logins for this account, or
 * its pool (MAX_FAILURES_PER_POOL_PER_HOUR: platform or managers) is full this
 * hour, logins in flight included. A TransportException
 * so that every caller that already handles transport failures (LF-1133,
 * the process history) treats it like the others; code 0 and this message
 * keep it out of the breaker's classifiers.
 *
 * LF-100521: $busy = nothing is full, but other logins stayed in flight (or
 * the guard's lock stayed taken) for MailLoginGuard::WAIT_SECONDS: the
 * message says so (REASON_BUSY), and the guard logged it as an error.
 * Either way nothing reached the server, so a caller may send the same
 * email by another path (the client email falls back to the platform).
 */
final class MailLoginsExhausted extends TransportException
{
    public function __construct(public readonly ?string $nextAttemptAt = null, public readonly bool $busy = false)
    {
        parent::__construct($busy ? MailLoginGuard::REASON_BUSY : MailLoginGuard::REASON);
    }
}
