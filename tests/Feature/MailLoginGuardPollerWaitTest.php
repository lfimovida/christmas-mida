<?php

namespace Tests\Feature;

use App\Models\UserMailbox;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxPoller;
use App\Support\MailLoginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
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
    use \Tests\Concerns\PinsStrictMailLoginLimits;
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

        // Her stored credentials were refused once (her client email, 40 minutes ago): the account
        // is capped until minute 60 (1 an hour since round 3); the managers' pool has 1 of 2 and is open.
        MailLoginGuard::recordFailure(self::HOST, 'smtp:mailbox', [], self::ADDRESS);
        $this->travel(40)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, null, 'mailboxes'));

        $this->app->make(MailboxPoller::class)->pollDue();

        $this->assertSame(0, $this->imap->opens, 'not attempted');
        $row->refresh();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $row->status);
        $this->assertSame(0, (int) $row->consecutive_failures, 'a capped attempt is not a refusal');
        $this->assertTrue($row->next_poll_at->between(now()->addMinutes(20), now()->addMinutes(22)), 'due when the account\'s window opens (minute 61), not in 5 minutes');
    }

    /**
     * Review round 2, LOW: a pool held only by logins in flight is a short
     * wait. The poller waits 10 s for them, then comes back in about 3
     * minutes (the 120 s a login may stay in flight, plus 1), not in 61.
     */
    public function test_logins_in_flight_postpone_the_mailbox_by_minutes_not_an_hour(): void
    {
        Sleep::fake();
        $owner = $this->staff('CreditManager', 'gc.a@lfimovida.pt');
        $this->imap->account(self::ADDRESS, 'certa');
        $row = UserMailbox::create(['user_id' => $owner->id, 'email' => self::ADDRESS, 'password' => 'certa', 'status' => UserMailbox::STATUS_ACTIVE, 'connected_at' => now()->subHour(), 'next_poll_at' => now()->subMinute()]);
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'imap', 'outra1@lfimovida.pt'));
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:mailbox', 'outra2@lfimovida.pt'));
        $this->assertTrue(MailLoginGuard::allows(self::HOST, self::ADDRESS, 'mailboxes'), 'logins in flight are not a cap');
        $this->assertEqualsWithDelta(now()->addSeconds(120)->timestamp, MailLoginGuard::nextAttemptAt(self::HOST, self::ADDRESS, 'mailboxes')->timestamp, 2);

        $this->app->make(MailboxPoller::class)->pollDue();

        $this->assertSame(0, $this->imap->opens, 'not attempted while the pool was full of logins in flight');
        $row->refresh();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $row->status);
        $this->assertSame(0, (int) $row->consecutive_failures);
        $this->assertTrue($row->next_poll_at->between(now()->addMinutes(2), now()->addMinutes(4)), 'about 3 minutes, not 61: ' . $row->next_poll_at);
    }
}
