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
 * the SMTP paths. LF-100521: the login takes its slot (pool «mailboxes»)
 * before it runs and gives it back on success. The account is the address
 * plus the version of her stored credentials (MailLoginGuard::credentialsChanged).
 */
class GuardedMailboxConnector implements MailboxConnector
{
    public function __construct(private readonly MailboxConnector $inner)
    {
    }

    public function open(string $email, string $password): MailboxSession
    {
        $host = (string) config('process_email.imap.host');

        $slot = MailLoginGuard::reserve($host, 'imap', $email);
        if ($slot === null) {
            $reason = MailLoginGuard::lastDenialReason();
            MailLoginGuard::denied($host, 'imap', username: $email);
            $until = MailLoginGuard::nextAttemptAt($host, $email, MailLoginGuard::POOL_MAILBOXES);

            throw new MailboxException(
                MailboxException::THROTTLED,
                $reason . ($until ? '; próxima tentativa às ' . $until->timezone(config('app.timezone') ?: 'Europe/Lisbon')->format('H:i') : '') . '.'
            );
        }

        try {
            $session = $this->inner->open($email, $password);
        } catch (\Throwable $e) {
            if ($e instanceof MailboxException && $e->kind === MailboxException::AUTH) {
                MailLoginGuard::refused($host, $slot, 'imap', username: $email);
            } else {
                MailLoginGuard::released($host, $slot, 'imap', $email);
            }

            throw $e;
        }
        MailLoginGuard::released($host, $slot, 'imap', $email);

        return $session;
    }

    public function inner(): MailboxConnector
    {
        return $this->inner;
    }
}
