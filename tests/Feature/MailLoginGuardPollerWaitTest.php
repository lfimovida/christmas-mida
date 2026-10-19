<?php

namespace Tests\Feature;

use App\Models\UserMailbox;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxPoller;
use App\Support\MailLoginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100521 — a mailbox whose ACCOUNT is capped (not its pool) waits for the
 * account's window (MailboxPoller::throttled), not the short connection
 * backoff: otherwise it would come back every 5 minutes to be refused the
 * slot again.
 */
class MailLoginGuardPollerWaitTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private const HOST = 'mail.example.invalid';
    private const ADDRESS = 'testes.site@lfimovida.pt';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.imap.host' => self::HOST]);
        Cache::flush();
        $this->app->instance(MailboxConnector::class, new GuardedMailboxConnector($this->imap));
    }

    public function test_a_capped_account_waits_for_its_own_window(): void
    {
        $owner = $this->staff('CreditManager', 'gc.a@lfimovida.pt');
        $this->imap->account(self::ADDRESS, 'certa');
        $row = UserMailbox::create(['user_id' => $owner->id, 'email' => self::ADDRESS, 'password' => 'certa', 'status' => UserMailbox::STATUS_ACTIVE, 'connected_at' => now()->subHour(), 'next_poll_at' => now()->subMinute()]);

        // The account was refused once on IMAP and, 40 minutes later, once as the platform's SMTP:
        // the account is capped until minute 60; the managers' pool has 1 of 2 and is open.
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], self::ADDRESS);
        $this->travel(40)->minutes();
        MailLoginGuard::recordFailure(self::HOST, 'smtp:default', [], self::ADDRESS);
        $this->assertTrue(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_MAILBOXES));

        $this->app->make(MailboxPoller::class)->pollDue();

        $this->assertSame(0, $this->imap->opens, 'not attempted');
        $row->refresh();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $row->status);
        $this->assertSame(0, (int) $row->consecutive_failures, 'a capped attempt is not a refusal');
        $this->assertTrue($row->next_poll_at->between(now()->addMinutes(20), now()->addMinutes(22)), 'due when the account\'s window opens (minute 61), not in 5 minutes');
    }
}
