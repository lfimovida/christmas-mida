<?php

namespace App\Services\ProcessEmail;

use App\Support\MailLoginGuard;

/**
 * LF-100519 — the IMAP side of the global cap on failed logins
 * (MailLoginGuard). Wraps the real connector: above the hourly cap for the
 * IMAP host, or for that address on it (LF-100521), no session is opened (the poller backs off as after a
 * cap: MailboxException::THROTTLED, which the poller turns into a wait for
 * the window and the on-demand read into «tenta de novo»), and every
 * refused login is counted against the host and the address, shared with
 * the SMTP paths.
 */
class GuardedMailboxConnector implements MailboxConnector
{
    public function __construct(private readonly MailboxConnector $inner)
    {
    }

    public function open(string $email, string $password): MailboxSession
    {
        $host = (string) config('process_email.imap.host');

        if (! MailLoginGuard::allows($host, $email)) {
            MailLoginGuard::denied($host, 'imap', username: $email);
            $until = MailLoginGuard::nextAttemptAt($host, $email);

            throw new MailboxException(
                MailboxException::THROTTLED,
                MailLoginGuard::REASON . ($until ? '; próxima tentativa às ' . $until->timezone(config('app.timezone') ?: 'Europe/Lisbon')->format('H:i') : '') . '.'
            );
        }

        try {
            return $this->inner->open($email, $password);
        } catch (MailboxException $e) {
            if ($e->kind === MailboxException::AUTH) {
                MailLoginGuard::recordFailure($host, 'imap', username: $email);
            }

            throw $e;
        }
    }

    public function inner(): MailboxConnector
    {
        return $this->inner;
    }
}
