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
 * logins per hour for the shared test account (1 as the platform's account,
 * 1 as the mailbox: LF-100521), and at most 3 per hour against the mail host
 * once a second account («ligar caixa» for her own address) joins.
 * LF-100521 changed this on purpose: the poller now stops at the first
 * refusal (it stopped at the second), so its second-hour attempt is gone.
 *
 * One scripted SMTP server (FakeSmtpStream) and one fake IMAP server, both
 * refusing the password, both counting what reached them.
 */
class MailLoginBanBrakesTest extends TestCase
{
    use \Tests\Concerns\PinsStrictMailLoginLimits;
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

        // 2. The poller: one login for the address, refused; LF-100521: both rows stop at once.
        $this->assertSame(['mailboxes' => 1, 'stored' => 0, 'failed' => 1], $poller->pollDue());
        $this->assertSame(2, $this->failedLogins());
        $this->assertSame([1, 1], UserMailbox::pluck('consecutive_failures')->all());
        $this->assertSame([UserMailbox::STATUS_AUTH_FAILED, UserMailbox::STATUS_AUTH_FAILED], UserMailbox::pluck('status')->all(), 'one refusal: both rows stop');
        Notification::assertSentToTimes($a, \App\Notifications\MailboxConnectionFailedNotification::class, 1);
        Notification::assertSentToTimes($b, \App\Notifications\MailboxConnectionFailedNotification::class, 1);
        $this->assertFalse(MailLoginGuard::allows(self::HOST, self::ADDRESS, 'mailboxes'), 'the shared mailbox is at its cap');
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'the host is not (LF-100521)');

        // 3. Another manual send and the scheduler: nothing reaches the server.
        $this->assertSame(MailCircuitBreaker::REASON_AUTH, $this->manualSend());
        $this->assertTrue(MailCircuitBreaker::shouldPostpone());
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        $this->artisan('reminders:real-estate-owner', ['--force' => true])->assertSuccessful();
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        $this->assertSame(2, $this->failedLogins());

        // 4. Half an hour later: the stopped rows are not polled.
        $this->travel(31)->minutes();
        $this->assertSame(['mailboxes' => 0, 'stored' => 0, 'failed' => 0], $poller->pollDue());
        $this->assertSame(2, $this->failedLogins());

        // 5. «Ligar caixa» by hand for HER address (another account on the host), wrong password:
        //    tried once (a password being tested is a version of its own); the refusal spends
        //    the host's third failure of the hour.
        // (APP_ENV is 'local' here for the autolink, which brings the CSRF check back.)
        $csrfOff = \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class;
        $this->withoutMiddleware($csrfOff)
            ->actingAs($a)->post(route('process-email.connect'), ['password' => 'errada'])->assertSessionHasErrors('password');
        $this->assertStringContainsString('recusou a palavra-passe', (string) session('errors')->first('password'));
        $this->assertSame(3, $this->failedLogins());
        $this->assertFalse(MailLoginGuard::allows(self::HOST), 'host budget spent: nobody logs in for the rest of the hour');
        $this->withoutMiddleware($csrfOff)
            ->actingAs($b)->post(route('process-email.connect'), ['password' => 'errada'])->assertSessionHasErrors('password');
        $this->assertStringContainsString('A palavra-passe não foi testada', (string) session('errors')->first('password'));
        $this->assertSame(3, $this->failedLogins(), 'the managers\' pool is full: not even tried');

        // 6. The hourly autolink does not revive the rows with the refused password.
        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        $this->assertSame([UserMailbox::STATUS_AUTH_FAILED, UserMailbox::STATUS_AUTH_FAILED], UserMailbox::pluck('status')->all());
        $this->assertSame(3, $this->failedLogins());

        // 7. Second hour: the breaker probes once (the platform's pool); the stopped rows stay stopped.
        $this->travel(32)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST));
        $this->assertStringContainsString('Failed to authenticate', $this->manualSend());
        $this->assertSame(4, $this->failedLogins());
        $this->assertSame(['mailboxes' => 0, 'stored' => 0, 'failed' => 0], $poller->pollDue());
        $this->assertSame(4, $this->failedLogins());

        // 8. A new MAIL_PASSWORD re-links them.
        config(['mail.mailers.smtp.password' => 'certa']);
        $this->artisan('process-email:dev-autolink')->assertSuccessful();
        $this->assertSame([UserMailbox::STATUS_ACTIVE, UserMailbox::STATUS_ACTIVE], UserMailbox::pluck('status')->all());
        $this->assertSame('certa', UserMailbox::first()->password);

        // Hour 1 (0'-31'): 3 failed logins; hour 2 (31'-63'): 2 (step 5's and the probe). Never more than 3.
        $this->assertSame(4, $this->failedLogins());
    }
}
