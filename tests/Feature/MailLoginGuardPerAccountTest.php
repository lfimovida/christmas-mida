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
use Illuminate\Support\Sleep;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\Support\FakeMailboxConnector;
use Tests\TestCase;

/**
 * LF-100521 — the platform SMTP and the managers' mailboxes share one mail
 * host (mail.lfimovida.pt in prod and DEV). The platform has its own pool
 * (1 refusal an hour), the managers share theirs (2 an hour), each account
 * stops at 2: however many mailboxes are stale, the platform mail goes on,
 * and the app never costs the host more than 3 refused logins an hour, logins
 * in flight included (the host bans the IP at the 5th; mida-meet adds 1).
 *
 * Scripted SMTP (FakeSmtpStream) and IMAP (FakeMailboxConnector) only.
 */
class MailLoginGuardPerAccountTest extends TestCase
{
    private const HOST = 'mail.example.invalid';
    private const PLATFORM = 'noreply@example.invalid';

    private FakeSmtpStream $platformServer;

    private SmtpTransport $platformTransport;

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
        $this->platformTransport = $breaker->inner()->inner();
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($this->platformTransport, $this->platformServer);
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
        } finally {
            // Each send as its own request: the scripted server answers every
            // body chunk, so a reused connection would read stale replies.
            $this->platformTransport->stop();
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

        // Her two refusals are also the managers' pool for the hour: the other managers wait.
        try {
            $guardedImap->open('outra@example.invalid', 'certa');
            $this->fail('the managers\' pool is full');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind);
        }
        $this->assertSame(0, $imap->opens);

        // An hour after her refusals, everyone may try again.
        $this->travel(61)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid', MailLoginGuard::POOL_MAILBOXES));
        $guardedImap->open('outra@example.invalid', 'certa')->logout();
        $this->assertSame(1, $imap->opens);
    }

    /**
     * Review M1: ten stale mailboxes retrying every 5 minutes for three hours
     * never stop the platform mail (before, the shared host count kept it
     * stopped for hours).
     */
    public function test_stale_mailboxes_never_stop_the_platform_mail(): void
    {
        $imap = new FakeMailboxConnector();
        $guardedImap = new GuardedMailboxConnector($imap);
        $refusing = new FakeSmtpStream(acceptAuth: false);
        $sent = 0;

        for ($minute = 0; $minute <= 180; $minute += 5) {
            foreach (range(1, 10) as $n) {
                $this->managerSend("gestora{$n}@example.invalid", $refusing);
                try {
                    $guardedImap->open("gestora{$n}@example.invalid", 'errada');
                } catch (MailboxException) {
                }
            }
            $this->assertFalse(MailCircuitBreaker::shouldPostpone(), "minute {$minute}");
            $this->assertNull($this->platformSend(), "minute {$minute}");
            $sent++;
            $this->travel(5)->minutes();
        }

        $this->assertSame($sent, $this->platformDataCommands(), 'every platform send went out');
        $this->assertSame(8, $refusing->authAttempts() + $imap->opens, 'the managers\' pool: 2 an hour (minutes 0, 60, 120, 180)');
    }

    public function test_the_platform_account_is_capped_like_any_other_with_its_own_pool(): void
    {
        $this->platformServer->acceptAuth = false;
        $this->assertSame(535, $this->platformSend()?->getCode());
        MailCircuitBreaker::recovered(); // look past the breaker: this test is about the guard
        $this->travel(1)->minutes();

        $this->assertFalse(MailLoginGuard::allows(self::HOST, self::PLATFORM, MailLoginGuard::POOL_PLATFORM));
        $this->assertTrue(MailCircuitBreaker::shouldPostpone(), 'the platform\'s pool: 1 refusal an hour');
        $this->assertSame(MailLoginGuard::REASON, MailCircuitBreaker::reason());
        $this->assertInstanceOf(MailLoginsExhausted::class, $this->platformSend());
        $this->assertSame(1, $this->platformServer->authAttempts());

        // The managers on the same host still send: their pool is untouched.
        $accepting = new FakeSmtpStream(acceptAuth: true);
        $this->assertNull($this->managerSend('gestora@example.invalid', $accepting));
        $this->assertSame(1, $accepting->authAttempts());
    }

    /**
     * The ban threshold: the platform and many accounts with wrong passwords,
     * every path retrying every five minutes for three hours. No rolling hour
     * sees more than 3 refused logins reach the server (a literal on purpose:
     * raising a budget must turn this red).
     */
    public function test_many_refused_accounts_never_exceed_three_refusals_in_any_hour(): void
    {
        $this->platformServer->acceptAuth = false;
        $imap = new FakeMailboxConnector();
        $guardedImap = new GuardedMailboxConnector($imap);
        $smtp = new FakeSmtpStream(acceptAuth: false);
        $accounts = ['a@example.invalid', 'b@example.invalid', 'c@example.invalid', 'd@example.invalid', 'e@example.invalid'];
        $refusedAt = [];
        $reached = fn (): int => $smtp->authAttempts() + $imap->opens + $this->platformServer->authAttempts();

        for ($minute = 0; $minute <= 180; $minute += 5) {
            $before = $reached();
            MailCircuitBreaker::recovered(); // the 535 breaker would hide the platform path: look past it
            $this->platformSend();
            foreach ($accounts as $address) {
                $this->managerSend($address, $smtp);
                try {
                    $guardedImap->open($address, 'errada');
                } catch (MailboxException) {
                }
            }
            for ($i = $reached() - $before; $i > 0; $i--) {
                $refusedAt[] = $minute;
            }
            $this->travel(5)->minutes();
        }

        $this->assertGreaterThan(6, count($refusedAt), 'the scenario does keep trying');
        foreach ($refusedAt as $from) {
            $inHour = count(array_filter($refusedAt, fn (int $at) => $at >= $from && $at < $from + 60));
            $this->assertLessThanOrEqual(3, $inHour, "hour starting at minute {$from}");
        }
        $this->assertSame(4, $this->platformServer->authAttempts(), 'the platform: 1 an hour (minutes 0, 60, 120, 180)');
    }

    /**
     * Review H1: two logins in flight hold the managers' pool before either
     * comes back, so a third one (another Apache worker) is not attempted:
     * it waits, and gives up when they do not return.
     */
    public function test_logins_in_flight_count_before_they_return(): void
    {
        Sleep::fake();
        $a = MailLoginGuard::reserve(self::HOST, 'imap', 'a@example.invalid');
        $b = MailLoginGuard::reserve(self::HOST, 'smtp:mailbox', 'b@example.invalid');
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertCount(2, MailLoginGuard::failuresWithin(self::HOST, null, MailLoginGuard::POOL_MAILBOXES), 'both slots are taken before any login returns');

        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'c@example.invalid'), 'a third login could make 3 refusals: not attempted');
        Sleep::assertSleptTimes(40); // it waited WAIT_SECONDS for the two in flight
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM), 'the platform\'s pool is its own');

        // Both refused: they stay; the managers' pool is full of failures, nobody waits for it.
        MailLoginGuard::refused(self::HOST, $a, 'imap', username: 'a@example.invalid');
        MailLoginGuard::refused(self::HOST, $b, 'smtp:mailbox', username: 'b@example.invalid');
        Sleep::fake();
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'c@example.invalid'));
        Sleep::assertNeverSlept();
    }

    public function test_a_successful_login_gives_its_slot_back_and_a_waiting_login_takes_it(): void
    {
        $a = MailLoginGuard::reserve(self::HOST, 'imap', 'a@example.invalid');
        MailLoginGuard::reserve(self::HOST, 'imap', 'b@example.invalid');

        // While the third login waits, the first one comes back accepted.
        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($a): void {
            MailLoginGuard::released(self::HOST, $a, 'imap', 'a@example.invalid');
        });
        $c = MailLoginGuard::reserve(self::HOST, 'imap', 'c@example.invalid');
        $this->assertNotNull($c);
        Sleep::assertSleptTimes(1);
        $this->assertCount(0, MailLoginGuard::failuresWithin(self::HOST, 'a@example.invalid'), 'a success leaves no trace');

        // A slot that never came back (the process died mid-login) counts as a failure after IN_FLIGHT_SECONDS.
        MailLoginGuard::released(self::HOST, $c, 'imap', 'c@example.invalid');
        $this->travel(MailLoginGuard::IN_FLIGHT_SECONDS + 1)->seconds();
        $d = MailLoginGuard::reserve(self::HOST, 'imap', 'd@example.invalid');
        $this->assertNotNull($d, 'one stale slot (b) and one free');
        Sleep::fake();
        $this->travel(MailLoginGuard::IN_FLIGHT_SECONDS + 1)->seconds();
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'e@example.invalid'));
        Sleep::assertNeverSlept();
    }
}
