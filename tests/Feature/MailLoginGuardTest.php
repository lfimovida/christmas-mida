<?php

namespace Tests\Feature;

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
 * the shared cache. LF-100521: MAX_FAILURES_PER_ACCOUNT_PER_HOUR (2) per
 * host + username, MAX_FAILURES_PER_HOST_PER_HOUR (3) for the whole host;
 * MailLoginGuardPerAccountTest covers the accounts sharing the host.
 */
class MailLoginGuardTest extends TestCase
{
    private const HOST = 'mail.example.invalid';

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
        $guard = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(LoginGuardTransport::class, $guard);
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($guard->inner(), $server);

        return $mailer;
    }

    public function test_two_failures_an_hour_close_the_account_until_the_oldest_one_expires(): void
    {
        $account = 'testes@example.invalid';
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account));
        $this->assertTrue(MailLoginGuard::allows(''), 'array/log mailers have no host and are never capped');

        $this->assertSame(1, MailLoginGuard::recordFailure(self::HOST, 'smtp:default', [], $account));
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account));
        $this->assertNull(MailLoginGuard::nextAttemptAt(self::HOST, $account));

        $this->travel(10)->minutes();
        $this->assertSame(2, MailLoginGuard::recordFailure('MAIL.example.invalid', 'imap', [], 'Testes@Example.invalid'), 'host and username are case-insensitive and shared across paths');
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account));
        $this->assertTrue(MailLoginGuard::allows('other.example.invalid', $account), 'per host');
        $this->assertEqualsWithDelta(now()->addMinutes(50)->timestamp, MailLoginGuard::nextAttemptAt(self::HOST, $account)->timestamp, 2, 'the oldest failure leaves the window first');

        $this->travel(49)->minutes();
        $this->assertFalse(MailLoginGuard::allows(self::HOST, $account));
        $this->travel(2)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, $account), 'one failure left in the window');
        $this->assertCount(1, MailLoginGuard::failuresWithin(self::HOST, $account));
        $this->assertCount(1, MailLoginGuard::failuresWithin(self::HOST));
    }

    public function test_three_failures_an_hour_close_the_host_for_every_account(): void
    {
        MailLoginGuard::recordFailure(self::HOST, 'smtp:default');
        $this->travel(10)->minutes();
        $this->assertSame(2, MailLoginGuard::recordFailure(self::HOST, 'imap'), 'a failure without a username counts against the host only');
        $this->assertTrue(MailLoginGuard::allows(self::HOST));
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'testes@example.invalid'));

        $this->assertSame(3, MailLoginGuard::recordFailure(self::HOST, 'imap'));
        $this->assertFalse(MailLoginGuard::allows(self::HOST));
        $this->assertFalse(MailLoginGuard::allows(self::HOST, 'testes@example.invalid'), 'an account that never failed waits too');
        $this->assertTrue(MailLoginGuard::allows('other.example.invalid'), 'per host');
        $this->assertEqualsWithDelta(now()->addMinutes(50)->timestamp, MailLoginGuard::nextAttemptAt(self::HOST)->timestamp, 2, 'the oldest failure leaves the window first');

        $this->travel(51)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'two failures left in the window');
    }

    /** The managers' own SMTP (Mail::build) is outside the breaker: the cap is what stops it. */
    public function test_the_managers_smtp_stops_at_the_cap_without_opening_a_socket(): void
    {
        $server = new FakeSmtpStream(advertisedAuth: 'PLAIN LOGIN', acceptAuth: false);

        foreach ([1, 2] as $attempt) {
            try {
                $this->refusingMailboxMailer($server)->raw('x', fn ($m) => $m->to('a@example.invalid')->from('gestora@example.invalid'));
                $this->fail('refused');
            } catch (TransportException $e) {
                $this->assertSame(535, $e->getCode());
            }
            $this->assertSame($attempt, $server->authAttempts());
        }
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
        $this->assertSame(2, $server->authAttempts());
    }

    /**
     * «Ligar caixa» tests the password with a real login: it is counted and
     * capped like the rest, when her account is capped and when the host is.
     */
    public function test_the_connect_test_is_not_attempted_once_the_account_or_the_host_is_capped(): void
    {
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'gestora@example.invalid');
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'gestora@example.invalid');
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'the host is not capped: only her account is');
        $this->assertConnectTestThrottled('gestora@example.invalid');

        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'outra@example.invalid');
        $this->assertFalse(MailLoginGuard::allows(self::HOST));
        $this->assertConnectTestThrottled('terceira@example.invalid');
    }

    private function assertConnectTestThrottled(string $address): void
    {
        try {
            app(SmtpMailerFactory::class)->verify($address, 'whatever');
            $this->fail('capped');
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

        foreach ([1, 2] as $attempt) {
            try {
                $guarded->open('gc@lfimovida.pt', 'errada');
                $this->fail('refused');
            } catch (MailboxException $e) {
                $this->assertSame(MailboxException::AUTH, $e->kind);
            }
            $this->assertSame($attempt, $fake->opens);
        }

        try {
            $guarded->open('gc@lfimovida.pt', 'certa');
            $this->fail('capped');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind, 'the poller waits for the window, nobody is alerted');
            $this->assertFalse($e->isAuth());
            $this->assertStringContainsString(MailLoginGuard::REASON, $e->getMessage());
            $this->assertMatchesRegularExpression('/próxima tentativa às \d\d:\d\d/', $e->getMessage());
        }
        $this->assertSame(2, $fake->opens, 'the right password is not even tried while the account is capped');
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'the other accounts on the host are not');
        $fake->account('outra@lfimovida.pt', 'certa');
        $guarded->open('outra@lfimovida.pt', 'certa');
        $this->assertSame(3, $fake->opens, 'another address logs in');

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
     * One SMTP refusal plus one IMAP refusal for the platform's account: both
     * paths are closed for that account and the scheduler postpones; a
     * manager's own account on the same host still sends.
     */
    public function test_smtp_and_imap_share_the_account_count_and_the_scheduler_postpones(): void
    {
        MailLoginGuard::recordFailure(self::HOST, 'smtp:default', [], 'testes@example.invalid');
        $this->assertFalse(MailCircuitBreaker::shouldPostpone());

        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'testes@example.invalid');
        $this->assertTrue(MailCircuitBreaker::shouldPostpone(), 'the reminders wait for the window');
        $this->assertSame(MailLoginGuard::REASON, MailCircuitBreaker::reason());
        $this->assertFalse(MailCircuitBreaker::isDown(), 'the breaker itself is not armed: it is the cap');

        $server = new FakeSmtpStream(acceptAuth: true);
        $this->refusingMailboxMailer($server)->raw('x', fn ($m) => $m->to('a@example.invalid')->from('gestora@example.invalid'));
        $this->assertSame(1, $server->authAttempts(), 'another account on the host is not capped');

        // The host budget: one more refusal from anyone closes every account.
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
