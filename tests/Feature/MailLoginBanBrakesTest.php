<?php

namespace Tests\Feature;

use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\MailServerUnavailable;
use App\Models\UserMailbox;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\MailboxPoller;
use App\Support\MailCircuitBreaker;
use App\Support\MailLoginGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100519 — acceptance: with the password refused, DEV as a whole (the
 * poller over the shared test mailbox, the scheduler's reminders, manual
 * sends, «ligar caixa», the hourly autolink) produces at most 2 failed
 * logins per hour against the mail host.
 *
 * One scripted SMTP server (FakeSmtpStream) and one fake IMAP server, both
 * refusing the password, both counting what reached them.
 */
class MailLoginBanBrakesTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private const HOST = 'mail.example.invalid';
    private const ADDRESS = 'testes.site@lfimovida.pt';

    private FakeSmtpStream $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'host' => self::HOST,
                'port' => 465,
                'username' => self::ADDRESS,
                'password' => 'errada',
                'timeout' => 1,
                'auth_mode' => 'login',
            ],
            'process_email.imap.host' => self::HOST,
            'process_email.smtp.host' => self::HOST,
            'process_email.dev_autolink' => true,
            'app.url' => 'https://lf.outsmartis.dev',
        ]);
        $this->app['env'] = 'local';
        Mail::forgetMailers();
        Cache::flush();

        // The real binding wraps the IMAP connector in the guard; here the fake
        // server gets the same wrapper.
        $this->app->instance(MailboxConnector::class, new GuardedMailboxConnector($this->imap));

        $this->smtp = new FakeSmtpStream(advertisedAuth: 'PLAIN LOGIN', acceptAuth: false);
        $breaker = Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertInstanceOf(CircuitBreakerTransport::class, $breaker);
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($breaker->inner()->inner(), $this->smtp);
    }

    private function failedLogins(): int
    {
        return $this->smtp->authAttempts() + $this->imap->opens;
    }

    private function manualSend(): ?string
    {
        try {
            Mail::raw('x', fn ($m) => $m->to('cliente@example.invalid'));

            return null;
        } catch (TransportException $e) {
            return $e->getMessage();
        }
    }

    public function test_with_the_password_refused_dev_fails_at_most_two_logins_an_hour(): void
    {
        Notification::fake();
        // The shared test mailbox, linked to two people (as the autolink does), with the refused password.
        $this->imap->account(self::ADDRESS, 'certa');
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditManager', 'gc.b@lfimovida.pt');
        foreach ([$a, $b] as $user) {
            UserMailbox::create(['user_id' => $user->id, 'email' => self::ADDRESS, 'password' => 'errada', 'status' => UserMailbox::STATUS_ACTIVE, 'connected_at' => now()->subHour(), 'next_poll_at' => now()->subMinute()]);
        }
        $poller = $this->app->make(MailboxPoller::class);

        // 1. A manual send: one AUTH, refused; the breaker opens for an hour.
        $this->assertStringContainsString('Failed to authenticate', $this->manualSend());
        $this->assertSame(1, $this->failedLogins());
        $this->assertSame(MailCircuitBreaker::CAUSE_AUTH, MailCircuitBreaker::cause());

        // 2. The poller: one login for the address, refused; both rows back off together.
        $this->assertSame(['mailboxes' => 1, 'stored' => 0, 'failed' => 1], $poller->pollDue());
        $this->assertSame(2, $this->failedLogins());
        $this->assertSame([1, 1], UserMailbox::pluck('consecutive_failures')->all());
        $this->assertFalse(MailLoginGuard::allows(self::HOST), 'the host is at the cap');

        // 3. Another manual send and the scheduler: nothing reaches the server.
        $this->assertSame(MailCircuitBreaker::REASON_AUTH, $this->manualSend());
        $this->assertTrue(MailCircuitBreaker::shouldPostpone());
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        $this->artisan('reminders:real-estate-owner', ['--force' => true])->assertSuccessful();
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        $this->assertSame(2, $this->failedLogins());

        // 4. Half an hour later both rows are due again: the cap stops them before the socket,
        //    and they wait for the window without counting a refusal.
        $this->travel(31)->minutes();
        $this->assertSame(['mailboxes' => 2, 'stored' => 0, 'failed' => 2], $poller->pollDue());
        $this->assertSame(2, $this->failedLogins());
        $this->assertSame([UserMailbox::STATUS_ACTIVE, UserMailbox::STATUS_ACTIVE], UserMailbox::pluck('status')->all(), 'a capped attempt is not a refusal');
        $this->assertSame([1, 1], UserMailbox::pluck('consecutive_failures')->all());
        $this->assertSame([MailboxException::AUTH, MailboxException::AUTH], UserMailbox::pluck('last_error_code')->all());
        foreach (UserMailbox::all() as $row) {
            $this->assertTrue($row->next_poll_at->between(now()->addMinutes(28), now()->addMinutes(31)), 'due when the window opens');
        }

        // 5. «Ligar caixa» by hand with the same password: told to try later, no login.
        // (APP_ENV is 'local' here for the autolink, which brings the CSRF check back.)
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->actingAs($a)->post(route('process-email.connect'), ['password' => 'errada'])->assertSessionHasErrors('password');
        $this->assertStringContainsString('Não foi possível ligar', (string) session('errors')->first('password'));
        $this->assertSame(2, $this->failedLogins());

        // 6. The hourly autolink does not touch the rows (same password, nothing refused yet by status).
        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        $this->assertSame(2, $this->failedLogins());

        // 7. Second hour: the breaker probes once, the poller gets one login; the cap closes again.
        $this->travel(32)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST));
        $this->assertStringContainsString('Failed to authenticate', $this->manualSend());
        $this->assertSame(3, $this->failedLogins());
        $this->assertSame(['mailboxes' => 1, 'stored' => 0, 'failed' => 1], $poller->pollDue());
        $this->assertSame(4, $this->failedLogins());
        $this->assertSame([UserMailbox::STATUS_AUTH_FAILED, UserMailbox::STATUS_AUTH_FAILED], UserMailbox::pluck('status')->all(), 'second refusal inside an hour: both rows stop');
        $this->assertFalse(MailLoginGuard::allows(self::HOST));
        Notification::assertSentToTimes($a, \App\Notifications\MailboxConnectionFailedNotification::class, 1);
        Notification::assertSentToTimes($b, \App\Notifications\MailboxConnectionFailedNotification::class, 1);

        // 8. The autolink must not revive them with the refused password; a new password re-links.
        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        $this->assertSame([UserMailbox::STATUS_AUTH_FAILED, UserMailbox::STATUS_AUTH_FAILED], UserMailbox::pluck('status')->all());
        config(['mail.mailers.smtp.password' => 'certa']);
        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        $this->assertSame([UserMailbox::STATUS_ACTIVE, UserMailbox::STATUS_ACTIVE], UserMailbox::pluck('status')->all());
        $this->assertSame('certa', UserMailbox::first()->password);

        // Two failed logins in each of the two hours.
        $this->assertSame(4, $this->failedLogins());
    }
}
