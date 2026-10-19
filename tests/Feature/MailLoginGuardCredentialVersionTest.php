<?php

namespace Tests\Feature;

use App\Models\UserMailbox;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\SmtpMailerFactory;
use App\Support\MailLoginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\FakeSmtpMailerFactory;
use Tests\TestCase;

/**
 * LF-100521 (review round 2, MED-1) — a manager's account in MailLoginGuard is
 * her address plus the VERSION of her stored credentials: 1 refusal an hour
 * per version. The poller gives up at that one refusal; «ligar caixa» with a
 * new password is a new version, so the old password's refusal never blocks
 * the fix, and once she has linked the mailbox again the poller reads at once.
 */
class MailLoginGuardCredentialVersionTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private const HOST = 'mail.example.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.imap.host' => self::HOST]);
        Cache::flush();
        $this->app->instance(MailboxConnector::class, new GuardedMailboxConnector($this->imap));
        $this->app->instance(SmtpMailerFactory::class, new FakeSmtpMailerFactory());
    }

    public function test_linking_again_with_a_new_password_is_not_blocked_by_the_old_ones_refusal(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc, 'antiga');
        $this->imap->setPassword($gc->email, 'nova'); // changed on the server, not here
        $this->app->make(SmtpMailerFactory::class)->passwords[$gc->email] = 'nova';

        // The poller: one refusal, and the mailbox stops (LF-100519 had 2).
        $this->app->make(MailboxPoller::class)->pollDue();
        $mailbox->refresh();
        $this->assertSame(1, $this->imap->opens);
        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->status);
        $this->assertSame(1, (int) $mailbox->consecutive_failures);
        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'gc.teste@lfimovida.pt', 'mailboxes'), 'the stored credentials are capped for the hour');

        // «Ligar caixa» with the new password: tried (a version of its own), stored.
        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'nova'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->imap->opens, 'the link test reached the server');
        $mailbox->refresh();
        $this->assertSame('nova', $mailbox->password);
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);

        // The new stored version starts its own count: the poller reads now, not in an hour.
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'gc.teste@lfimovida.pt', 'mailboxes'));
        $this->assertSame(['mailboxes' => 1, 'stored' => 0, 'failed' => 0], $this->app->make(MailboxPoller::class)->pollDue());
        $this->assertSame(3, $this->imap->opens);
    }

    public function test_a_refused_link_test_is_one_of_the_managers_two_slots(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditManager', 'gc.outra@lfimovida.pt');
        $this->imap->account($gc->email, 'certa');
        $this->app->make(SmtpMailerFactory::class)->passwords = [$gc->email => 'certa', $other->email => 'certa'];

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'errada'])
            ->assertSessionHasErrors(['password' => 'O servidor de email recusou a palavra-passe de gc.teste@lfimovida.pt.']);
        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'certa'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->imap->opens, 'her typo does not lock her out of the fix');

        // Her refused test still counts: one more refusal fills the managers' pool (2 an hour).
        $this->imap->account($other->email, 'certa');
        $this->actingAs($other)->post(route('process-email.connect'), ['password' => 'errada'])->assertSessionHasErrors('password');
        $this->assertSame(3, $this->imap->opens);
        $this->assertFalse(MailLoginGuard::allows(self::HOST, null, 'mailboxes'));
        $this->actingAs($other)->post(route('process-email.connect'), ['password' => 'certa'])->assertSessionHasErrors('password');
        $this->assertSame(3, $this->imap->opens, 'the pool is full: not tried');
    }
}
