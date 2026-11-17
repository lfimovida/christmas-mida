<?php

namespace Tests\Feature;

use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\LoginGuardTransport;
use App\Mail\Transport\MailLoginsExhausted;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\ProcessEmailSender;
use App\Services\ProcessEmail\SmtpMailerFactory;
use App\Support\MailCircuitBreaker;
use App\Support\MailLoginGuard;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\Support\FakeMailboxConnector;
use Tests\TestCase;

/**
 * LF-100519 — the cap on failed logins per mail host, counted across every
 * path (platform SMTP, the managers' SMTP, the «ligar caixa» test, IMAP), in
 * the shared cache. LF-100521: 1 per account (host + username, and the
 * version of a manager's stored credentials), 1 for the platform's pool and
 * 2 for the managers' pool on each host;
 * MailLoginGuardPerAccountTest covers the accounts sharing the host.
 */
class MailLoginGuardTest extends TestCase
{
    use \Tests\Concerns\PinsStrictMailLoginLimits;
    private const HOST = 'mail.example.invalid';
    private const PLATFORM_ACCOUNT = 'testes@example.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'host' => self::HOST,
                'port' => 465,
                'username' => 'testes@example.invalid',
                'password' => 'wrong-password',
                'timeout' => 1,
                'auth_mode' => 'login',
            ],
            'process_email.imap.host' => self::HOST,
            'process_email.smtp.host' => self::HOST,
            'process_email.smtp.port' => 465,
        ]);
        Mail::forgetMailers();
        Cache::flush();
    }

    private function refusingMailboxMailer(FakeSmtpStream $server): Mailer
    {
        $mailer = Mail::build(ProcessEmailSender::smtpConfig('gestora@example.invalid', 'wrong'));
        $breaker = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(CircuitBreakerTransport::class, $breaker, 'LF-100510: her server\'s breaker');
        $guard = $breaker->inner();
        $this->assertInstanceOf(LoginGuardTransport::class, $guard);
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($guard->inner(), $server);

        return $mailer;
    }

    public function test_one_failure_an_hour_closes_the_account_until_it_expires(): void
    {
        $account = 'testes@example.invalid';
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account));
        $this->assertTrue(MailLoginGuard::allows(''), 'array/log mailers have no host and are never capped');

        // LF-100521: 1 an hour per account (it was 2).
        $this->assertSame(1, MailLoginGuard::recordFailure('MAIL.example.invalid', 'imap', [], 'Testes@Example.invalid'));
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account), 'host and username are case-insensitive');
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account, MailLoginGuard::POOL_MAILBOXES), 'her SMTP is the same account as her IMAP');
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account, MailLoginGuard::POOL_PLATFORM), 'the platform\'s account with that username counts apart');
        $this->assertTrue(MailLoginGuard::allows('other.example.invalid', $account), 'per host');
        $this->assertEqualsWithDelta(now()->addMinutes(60)->timestamp, MailLoginGuard::nextAttemptAt(self::HOST, $account)->timestamp, 2, 'the failure leaves the window after the hour');

        $this->travel(59)->minutes();
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account));
        $this->travel(2)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account));
        $this->assertCount(0, MailLoginGuard::failuresWithin(self::HOST, $account));
        $this->assertCount(0, MailLoginGuard::failuresWithin(self::HOST));
    }

    public function test_each_pool_has_its_own_budget_on_the_host(): void
    {
        MailLoginGuard::recordFailure(self::HOST, 'smtp:default');
        $this->assertFalse(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_PLATFORM), 'the platform: 1 an hour');
        $this->assertTrue(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_MAILBOXES), 'the managers keep theirs');

        $this->travel(10)->minutes();
        $this->assertSame(2, MailLoginGuard::recordFailure(self::HOST, 'imap'), 'a failure without a username counts against its pool only');
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid', MailLoginGuard::POOL_MAILBOXES));
        $this->assertSame(3, MailLoginGuard::recordFailure(self::HOST, 'smtp:mailbox'));
        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid', MailLoginGuard::POOL_MAILBOXES), 'an account that never failed waits for its pool');
        $this->assertFalse(MailLoginGuard::allows(self::HOST), 'host as a whole: 3 an hour');
        $this->assertTrue(MailLoginGuard::allows('other.example.invalid', null, MailLoginGuard::POOL_MAILBOXES), 'per host');
        $this->assertEqualsWithDelta(now()->addMinutes(60)->timestamp, MailLoginGuard::nextAttemptAt(self::HOST, null, MailLoginGuard::POOL_MAILBOXES)->timestamp, 2, 'the oldest failure of the pool leaves the window first');

        $this->travel(51)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_PLATFORM), 'the platform failure of minute 0 left the window');
        $this->assertFalse(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_MAILBOXES));
        $this->travel(10)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, null, MailLoginGuard::POOL_MAILBOXES));
    }

    /** The managers' own SMTP (Mail::build) is outside the breaker: the cap is what stops it. */
    public function test_the_managers_smtp_stops_at_the_cap_without_opening_a_socket(): void
    {
        $server = new FakeSmtpStream(advertisedAuth: 'PLAIN LOGIN', acceptAuth: false);

        try {
            $this->refusingMailboxMailer($server)->raw('x', fn ($m) => $m->to('a@example.invalid')->from('gestora@example.invalid'));
            $this->fail('refused');
        } catch (TransportException $e) {
            $this->assertSame(535, $e->getCode());
        }
        $this->assertSame(1, $server->authAttempts());
        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid'));

        $commands = count($server->commands);
        try {
            $this->refusingMailboxMailer($server)->raw('y', fn ($m) => $m->to('b@example.invalid')->from('gestora@example.invalid'));
            $this->fail('capped');
        } catch (MailLoginsExhausted $e) {
            $this->assertSame(MailLoginGuard::REASON, $e->getMessage());
            $this->assertNotNull($e->nextAttemptAt);
        }
        $this->assertSame($commands, count($server->commands), 'not even a greeting');
        $this->assertSame(1, $server->authAttempts(), 'LF-100521: one refusal an hour per account');
    }

    /**
     * «Ligar caixa» tests the password with a real login: it is counted and
     * capped like the rest, when her account is capped and when the host is.
     */
    public function test_the_connect_test_is_not_attempted_once_the_account_or_the_host_is_capped(): void
    {
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'gestora@example.invalid');
        $this->assertConnectTestThrottled('gestora@example.invalid', 'her stored credentials are capped (the HTTP «ligar caixa» tests a NEW version: MailLoginGuardCredentialVersionTest)');
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'outra@example.invalid');
        $this->assertConnectTestThrottled('terceira@example.invalid', 'two refusals fill the managers\' pool');
        $this->assertTrue(MailLoginGuard::allows(self::HOST, self::PLATFORM_ACCOUNT, MailLoginGuard::POOL_PLATFORM), 'never the platform\'s');
    }

    private function assertConnectTestThrottled(string $address, string $why = 'capped'): void
    {
        try {
            app(SmtpMailerFactory::class)->verify($address, 'whatever');
            $this->fail($why);
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind, 'not a wrong password: she is told to try later');
            $this->assertFalse($e->isAuth());
            $this->assertStringContainsString(MailLoginGuard::REASON, $e->getMessage());
        }
    }

    public function test_the_imap_connector_counts_refusals_and_stops_at_the_cap(): void
    {
        $fake = new FakeMailboxConnector();
        $fake->account('gc@lfimovida.pt', 'certa');
        $guarded = new GuardedMailboxConnector($fake);

        try {
            $guarded->open('gc@lfimovida.pt', 'errada');
            $this->fail('refused');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::AUTH, $e->kind);
        }
        $this->assertSame(1, $fake->opens);

        try {
            $guarded->open('gc@lfimovida.pt', 'certa');
            $this->fail('capped');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind, 'the poller waits for the window, nobody is alerted');
            $this->assertFalse($e->isAuth());
            $this->assertStringContainsString(MailLoginGuard::REASON, $e->getMessage());
            $this->assertMatchesRegularExpression('/próxima tentativa às \d\d:\d\d/', $e->getMessage());
        }
        $this->assertSame(1, $fake->opens, 'the same stored credentials are not tried again within the hour');
        // LF-100521: her one refusal is one of the managers' two slots: another manager still logs in.
        $fake->account('outra@lfimovida.pt', 'certa');
        $guarded->open('outra@lfimovida.pt', 'certa')->logout();
        $this->assertSame(2, $fake->opens);
        $this->assertTrue(MailLoginGuard::allows(self::HOST, self::PLATFORM_ACCOUNT, MailLoginGuard::POOL_PLATFORM));

        // A credential that no longer decrypts is not a login: it does not count.
        $fake->failWith = MailboxException::CONNECTION;
        $this->travel(61)->minutes();
        try {
            $guarded->open('gc@lfimovida.pt', 'certa');
        } catch (MailboxException) {
        }
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'a connection failure is not a refused login');
    }

    public function test_the_imap_binding_is_guarded(): void
    {
        $this->assertInstanceOf(GuardedMailboxConnector::class, app(\App\Services\ProcessEmail\MailboxConnector::class));
        $this->assertInstanceOf(\App\Services\ProcessEmail\ImapConnector::class, app(\App\Services\ProcessEmail\MailboxConnector::class)->inner());
    }

    /**
     * The platform's account: its pool allows 1 refusal an hour, so the
     * scheduler postpones after the first one. The same account refused on
     * IMAP shares the account count; a manager's own account still sends
     * until the managers' pool is full.
     */
    public function test_the_platform_pool_postpones_the_scheduler_and_the_managers_pool_is_separate(): void
    {
        $this->assertFalse(MailCircuitBreaker::shouldPostpone());
        MailLoginGuard::recordFailure(self::HOST, 'smtp:default', [], self::PLATFORM_ACCOUNT);
        $this->assertTrue(MailCircuitBreaker::shouldPostpone(), 'the reminders wait for the window');
        $this->assertSame(MailLoginGuard::REASON, MailCircuitBreaker::reason());
        $this->assertFalse(MailCircuitBreaker::isDown(), 'the breaker itself is not armed: it is the cap');

        MailLoginGuard::recordFailure(self::HOST, 'imap', [], self::PLATFORM_ACCOUNT);
        $this->assertFalse(MailLoginGuard::allows(self::HOST, self::PLATFORM_ACCOUNT, MailLoginGuard::POOL_MAILBOXES), 'SMTP and IMAP share the account');

        $server = new FakeSmtpStream(acceptAuth: true);
        $this->refusingMailboxMailer($server)->raw('x', fn ($m) => $m->to('a@example.invalid')->from('gestora@example.invalid'));
        $this->assertSame(1, $server->authAttempts(), 'another account, one slot left in the managers\' pool');

        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'outra@example.invalid');
        $server = new FakeSmtpStream(acceptAuth: true);
        try {
            $this->refusingMailboxMailer($server)->raw('y', fn ($m) => $m->to('a@example.invalid')->from('gestora@example.invalid'));
            $this->fail('capped');
        } catch (MailLoginsExhausted) {
        }
        $this->assertSame([], $server->commands);
    }
}
