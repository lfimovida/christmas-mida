<?php

namespace Tests\Concerns;

/**
 * The MailLoginGuard scenario tests (LF-100519 / LF-100521) walk through the
 * strict profile, 1 per account / 1 platform / 2 mailboxes (host 3), that was
 * the default until 02/11 and is what the env goes back to if the mail host
 * ever withdraws its permission. They pin it here, through the same config
 * the guard reads, so the scenarios keep exercising that profile; the
 * defaults and the env overrides are MailLoginGuardLimitsTest's.
 */
trait PinsStrictMailLoginLimits
{
    protected function setUpPinsStrictMailLoginLimits(): void
    {
        config([
            'mail_login_guard.max_failures_per_account' => 1,
            'mail_login_guard.max_failures_platform' => 1,
            'mail_login_guard.max_failures_mailboxes' => 2,
            'mail_login_guard.window_seconds' => 3600,
        ]);
    }
}
