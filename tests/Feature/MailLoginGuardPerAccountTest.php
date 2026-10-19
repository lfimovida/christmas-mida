<?php

namespace Tests\Feature;

use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\LoginGuardTransport;
use App\Mail\Transport\MailLoginsExhausted;
use App\Services\ProcessEmail\GuardedMailboxConnector;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\ProcessEmailSender;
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
 * LF-100521 — the platform SMTP and the managers' mailboxes share one mail
 * host (mail.lfimovida.pt in prod and DEV). One manager's wrong password
 * stops HER account for the hour (2 refusals), not the platform mail nor the
 * other managers; the host budget (3 refusals an hour, every account) still
 * keeps the IP under the host's ban threshold of 5.
 *
 * Scripted SMTP (FakeSmtpStream) and IMAP (FakeMailboxConnector) only.
 */
class MailLoginGuardPerAccountTest extends TestCase
{
    private const HOST = 'mail.example.invalid';
    private const PLATFORM = 'noreply@example.invalid';

    private FakeSmtpStream $platformServer;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'host' => self::HOST,
                'port' => 465,
                'username' => self::PLATFORM,
                'password' => 'certa',
                'timeout' => 1,
                'auth_mode' => 'login',
            ],
            'mail.from.address' => self::PLATFORM,
            'process_email.imap.host' => self::HOST,
            'process_email.smtp.host' => self::HOST,
            'process_email.smtp.port' => 465,
        ]);
        Mail::forgetMailers();
        Cache::flush();

        $this->platformServer = new FakeSmtpStream(acceptAuth: true);
        $breaker = Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertInstanceOf(CircuitBreakerTransport::class, $breaker);
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($breaker->inner()->inner(), $this->platformServer);
    }

    private function managerMailer(string $address, FakeSmtpStream $server): Mailer
    {
        $mailer = Mail::build(ProcessEmailSender::smtpConfig($address, 'errada'));
        $guard = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(LoginGuardTransport::class, $guard);
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($guard->inner(), $server);

        return $mailer;
    }

    private function managerSend(string $address, FakeSmtpStream $server): ?TransportException
    {
        try {
            $this->managerMailer($address, $server)->raw('x', fn ($m) => $m->to('cliente@example.invalid')->from($address));

            return null;
        } catch (TransportException $e) {
            return $e;
        }
    }

    private function platformSend(): ?TransportException
    {
        try {
            Mail::raw('lembrete', fn ($m) => $m->to('cliente@example.invalid'));

            return null;
        } catch (TransportException $e) {
            return $e;
        }
    }

    private function platformDataCommands(): int
    {
        return count(array_filter($this->platformServer->commands, fn (string $c) => str_starts_with($c, 'DATA')));
    }

    public function test_one_managers_wrong_password_stops_her_account_not_the_platform_mail(): void
    {
        $imap = new FakeMailboxConnector();
        $imap->account('outra@example.invalid', 'certa');
        $guardedImap = new GuardedMailboxConnector($imap);
        $refusing = new FakeSmtpStream(acceptAuth: false);

        // Her SMTP refuses the password twice: her account is capped.
        foreach ([1, 2] as $attempt) {
            $this->assertSame(535, $this->managerSend('gestora@example.invalid', $refusing)?->getCode());
            $this->assertSame($attempt, $refusing->authAttempts());
        }
        $this->assertInstanceOf(MailLoginsExhausted::class, $this->managerSend('gestora@example.invalid', $refusing));
        $this->assertSame(2, $refusing->authAttempts(), 'her third send is not attempted');

        // Her IMAP is the same account: not attempted either.
        try {
            $guardedImap->open('GESTORA@example.invalid', 'errada');
            $this->fail('her account is capped');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind);
        }
        $this->assertSame(0, $imap->opens);

        // The platform mail goes on: no postponing, the send reaches the server.
        $this->assertFalse(MailCircuitBreaker::shouldPostpone());
        $this->assertFalse(MailCircuitBreaker::isDown(), 'a manager\'s SMTP never arms the platform breaker');
        $this->assertNull($this->platformSend());
        $this->assertSame(1, $this->platformDataCommands());

        // Another manager on the same host still reads her mailbox.
        $guardedImap->open('outra@example.invalid', 'certa')->logout();
        $this->assertSame(1, $imap->opens);

        // An hour after her first refusal, she may try again.
        $this->travel(61)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid'));
    }

    public function test_the_host_budget_pauses_every_account_platform_included(): void
    {
        $refusing = new FakeSmtpStream(acceptAuth: false);
        $this->managerSend('gestora@example.invalid', $refusing);
        $this->managerSend('gestora@example.invalid', $refusing);
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'two refusals: only her account');

        $this->travel(10)->minutes();
        $this->managerSend('outra@example.invalid', $refusing);
        $this->assertSame(3, $refusing->authAttempts());
        $this->assertFalse(MailLoginGuard::allows(self::HOST), 'the third refusal of the hour spends the host budget');

        // Everyone waits, the platform included: the scheduler postpones and a send is not attempted.
        $this->assertTrue(MailCircuitBreaker::shouldPostpone());
        $this->assertSame(MailLoginGuard::REASON, MailCircuitBreaker::reason());
        $commands = count($this->platformServer->commands);
        $this->assertSame(MailLoginGuard::REASON, $this->platformSend()?->getMessage());
        $this->assertSame($commands, count($this->platformServer->commands), 'not even a greeting');
        $this->assertInstanceOf(MailLoginsExhausted::class, $this->managerSend('terceira@example.invalid', new FakeSmtpStream(acceptAuth: true)));

        // When the refusals of minute 0 leave the window the host reopens.
        $this->travel(51)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST));
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'outra@example.invalid'));
        $this->assertFalse(MailCircuitBreaker::shouldPostpone());
        $this->assertNull($this->platformSend());
        $this->assertSame(1, $this->platformDataCommands());
    }

    public function test_the_platform_account_is_capped_like_any_other(): void
    {
        $this->platformServer->acceptAuth = false;
        $this->assertSame(535, $this->platformSend()?->getCode());
        MailCircuitBreaker::recovered(); // look past the breaker: this test is about the guard
        $this->travel(1)->minutes();
        $this->assertSame(535, $this->platformSend()?->getCode());
        MailCircuitBreaker::recovered();

        $this->assertFalse(MailLoginGuard::allows(self::HOST, self::PLATFORM));
        $this->assertTrue(MailLoginGuard::allows(self::HOST), 'two refusals of one account are not the host budget');
        $this->assertTrue(MailCircuitBreaker::shouldPostpone(), 'the platform\'s own account is capped');
        $this->assertSame(MailLoginGuard::REASON, MailCircuitBreaker::reason());
        $this->assertSame(2, $this->platformServer->authAttempts());
        $this->assertInstanceOf(MailLoginsExhausted::class, $this->platformSend());

        // A manager on the same host still sends.
        $accepting = new FakeSmtpStream(acceptAuth: true);
        $this->assertNull($this->managerSend('gestora@example.invalid', $accepting));
        $this->assertSame(1, $accepting->authAttempts());
    }

    /**
     * The ban threshold: many accounts with wrong passwords, every path
     * retrying every five minutes for three hours. No rolling hour sees more
     * than MAX_FAILURES_PER_HOST_PER_HOUR refused logins reach the server.
     */
    public function test_many_refused_accounts_never_exceed_the_host_budget_in_any_hour(): void
    {
        $imap = new FakeMailboxConnector();
        $guardedImap = new GuardedMailboxConnector($imap);
        $smtp = new FakeSmtpStream(acceptAuth: false);
        $accounts = ['a@example.invalid', 'b@example.invalid', 'c@example.invalid', 'd@example.invalid', 'e@example.invalid'];
        $refusedAt = [];

        for ($minute = 0; $minute <= 180; $minute += 5) {
            foreach ($accounts as $address) {
                $before = $smtp->authAttempts() + $imap->opens;
                $this->managerSend($address, $smtp);
                try {
                    $guardedImap->open($address, 'errada');
                } catch (MailboxException) {
                }
                $reached = $smtp->authAttempts() + $imap->opens - $before;
                for ($i = 0; $i < $reached; $i++) {
                    $refusedAt[] = $minute;
                }
            }
            $this->travel(5)->minutes();
        }

        $this->assertGreaterThan(MailLoginGuard::MAX_FAILURES_PER_HOST_PER_HOUR, count($refusedAt), 'the scenario does keep trying');
        foreach ($refusedAt as $from) {
            $inHour = count(array_filter($refusedAt, fn (int $at) => $at >= $from && $at < $from + 60));
            $this->assertLessThanOrEqual(MailLoginGuard::MAX_FAILURES_PER_HOST_PER_HOUR, $inHour, "hour starting at minute {$from}");
        }
        $this->assertLessThan(5, MailLoginGuard::MAX_FAILURES_PER_HOST_PER_HOUR, 'below the host\'s ban threshold');
    }
}
