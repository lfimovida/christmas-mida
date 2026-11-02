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
use Illuminate\Support\Facades\Log;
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
 * stops at 1: however many mailboxes are stale, the platform mail goes on,
 * and the app never costs the host more than 3 refused logins an hour, logins
 * in flight included (the host bans the IP at the 5th; mida-meet adds 1).
 *
 * Scripted SMTP (FakeSmtpStream) and IMAP (FakeMailboxConnector) only.
 */
class MailLoginGuardPerAccountTest extends TestCase
{
    use \Tests\Concerns\PinsStrictMailLoginLimits;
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
        $breaker = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(CircuitBreakerTransport::class, $breaker, 'LF-100510: her server\'s breaker');
        $guard = $breaker->inner();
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

        // Her SMTP refuses the password once: her account is capped (round 3: 1 an hour).
        $this->assertSame(535, $this->managerSend('gestora@example.invalid', $refusing)?->getCode());
        $this->assertSame(1, $refusing->authAttempts());
        $this->assertInstanceOf(MailLoginsExhausted::class, $this->managerSend('gestora@example.invalid', $refusing));
        $this->assertSame(1, $refusing->authAttempts(), 'her second send is not attempted');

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

        // Review round 2 MED-1: her one refusal is one of the managers' two slots; the others keep working.
        $guardedImap->open('outra@example.invalid', 'certa')->logout();
        $this->assertSame(1, $imap->opens);

        // A second stale mailbox fills the managers' pool: now the others wait.
        $this->assertSame(535, $this->managerSend('segunda@example.invalid', $refusing)?->getCode());
        try {
            $guardedImap->open('outra@example.invalid', 'certa');
            $this->fail('the managers\' pool is full');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind);
        }
        $this->assertSame(1, $imap->opens);

        // An hour after the refusals, everyone may try again.
        $this->travel(61)->minutes();
        $this->assertTrue(MailLoginGuard::allows(self::HOST, 'gestora@example.invalid', MailLoginGuard::POOL_MAILBOXES));
        $guardedImap->open('outra@example.invalid', 'certa')->logout();
        $this->assertSame(2, $imap->opens);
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

        // A slot in the managers' pool that never came back (the process died mid-login) counts as a failure after 120 s.
        MailLoginGuard::released(self::HOST, $c, 'imap', 'c@example.invalid');
        $this->travel(121)->seconds();
        $d = MailLoginGuard::reserve(self::HOST, 'imap', 'd@example.invalid');
        $this->assertNotNull($d, 'one stale slot (b) and one free');
        Sleep::fake();
        $this->travel(121)->seconds();
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'e@example.invalid'));
        Sleep::assertNeverSlept();
    }

    /**
     * Review round 2, MED-2: a platform login whose process was killed
     * mid-login is released after 120 s, so the platform mail goes on; it
     * still counts against the host, so the managers get one slot less and
     * the host never sees more than 3 in the hour.
     */
    public function test_a_dead_platform_login_is_released_after_120_seconds_but_still_counts_for_the_host(): void
    {
        Sleep::fake();
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM), 'a login that never comes back');

        $this->travel(119)->seconds();
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM), 'still in flight: the next one waits');
        $this->travel(2)->seconds();
        Sleep::fake();
        $next = MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM);
        $this->assertNotNull($next, 'after 120 s the dead slot is released: the platform mail goes on');
        Sleep::assertNeverSlept();
        $this->assertFalse(MailCircuitBreaker::shouldPostpone());

        // That login is refused: the platform's pool is full for the hour.
        MailLoginGuard::refused(self::HOST, $next, 'smtp:default', username: self::PLATFORM);
        $this->assertFalse(MailLoginGuard::allows(self::HOST, self::PLATFORM, 'platform'));

        // The host: dead slot + refusal = 2, so the managers get 1, not 2.
        $a = MailLoginGuard::reserve(self::HOST, 'imap', 'a@example.invalid');
        $this->assertNotNull($a);
        MailLoginGuard::refused(self::HOST, $a, 'imap', username: 'a@example.invalid');
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'b@example.invalid'), '3 an hour on the host, the dead login included');
        Sleep::assertNeverSlept();
        $this->assertFalse(MailLoginGuard::lastDenialWasBusy(), 'full, not busy');
    }

    /**
     * André 20/10 («não pode acontecer»): dead platform logins count for the
     * host, and the platform respects the host total too. Three logins killed
     * mid-login (each may have been a real refusal at the server) fill the
     * host: a fourth platform login is not tried until the first expires.
     */
    public function test_dead_platform_logins_never_let_the_host_pass_three_in_the_hour(): void
    {
        foreach (range(1, 3) as $i) {
            Sleep::fake();
            $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM), "dead login {$i}");
            $this->travel(MailLoginGuard::IN_FLIGHT_SECONDS + 1)->seconds();
        }

        Sleep::fake();
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM), 'a 4th login would be the 4th refusal in the hour');
        $this->assertNull(MailLoginGuard::reserve(self::HOST, 'imap', 'a@example.invalid'), 'the managers wait too');
        $this->assertFalse(MailLoginGuard::lastDenialWasBusy(), 'full, not busy');

        // When the first dead login leaves the hour, one slot opens again.
        $this->travel(MailLoginGuard::windowSeconds() - 3 * (MailLoginGuard::IN_FLIGHT_SECONDS + 1) + 5)->seconds();
        Sleep::fake();
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM));
    }

    /**
     * Review round 6, MED: the server counts its hour from the refusal. Three
     * slow refusals (12 s each) and three fast ones right after the guard's
     * hour must never sit inside the same server hour.
     */
    public function test_the_hour_starts_at_the_refusal_not_at_the_reservation(): void
    {
        $logins = [['smtp:default', self::PLATFORM], ['imap', 'a@example.invalid'], ['imap', 'b@example.invalid']];
        $slots = [];
        foreach ($logins as [$path, $user]) {
            Sleep::fake();
            $slots[] = [MailLoginGuard::reserve(self::HOST, $path, $user), $path, $user];
        }
        $this->travel(12)->seconds();
        foreach ($slots as [$id, $path, $user]) {
            $this->assertNotNull($id);
            MailLoginGuard::refused(self::HOST, $id, $path, username: $user);
        }

        // One hour after the reservations, but 12 s before the hour of the refusals ends.
        $this->travel(MailLoginGuard::windowSeconds() - 12 + 1)->seconds();
        foreach ([['smtp:default', self::PLATFORM], ['imap', 'c@example.invalid']] as [$path, $user]) {
            Sleep::fake();
            $this->assertNull(MailLoginGuard::reserve(self::HOST, $path, $user), "{$path}: the server still counts the 3 refusals");
        }

        $this->travel(12)->seconds();
        Sleep::fake();
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'imap', 'c@example.invalid'), 'the hour of the refusals is over');
    }

    /**
     * Review round 2, MED-2: the platform holds one login at a time. A burst
     * waits (10 s, wall clock), then fails with its own reason, logged as an
     * error; nothing reaches the server.
     */
    public function test_a_platform_burst_waits_ten_seconds_then_fails_with_a_logged_error(): void
    {
        Log::spy();
        Sleep::fake(syncWithCarbon: true);
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM), 'another worker\'s login in flight');
        $start = now()->copy();

        $e = $this->platformSend();

        $this->assertInstanceOf(MailLoginsExhausted::class, $e);
        $this->assertTrue($e->busy);
        $this->assertSame('servidor de email ocupado com outros logins; tente de novo dentro de instantes', $e->getMessage());
        $this->assertEqualsWithDelta(10, $start->diffInMilliseconds(now()) / 1000, 0.5, 'it waited 10 s');
        $this->assertSame(0, $this->platformServer->authAttempts());
        $this->assertFalse(MailCircuitBreaker::isDown(), 'a busy guard does not arm the breaker');
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'ocupado durante 10 s')
            && ($context['pool'] ?? null) === 'platform' && ($context['cause'] ?? null) === 'in_flight' && ($context['in_flight'] ?? null) === 1)->once();
    }

    /** Review round 2, gap: without the per-host lock no login is tried (fail closed). */
    public function test_without_the_lock_no_login_is_tried(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $imap = new FakeMailboxConnector();
        $imap->account('a@example.invalid', 'certa');
        $guardedImap = new GuardedMailboxConnector($imap);
        $held = \App\Support\MailGuardStore::cache()->lock('mail:login-failures:mail.example.invalid:lock', 600);
        $this->assertTrue($held->get(), 'another process holds the lock');

        try {
            $guardedImap->open('a@example.invalid', 'certa');
            $this->fail('no login without the lock');
        } catch (MailboxException $e) {
            $this->assertSame(MailboxException::THROTTLED, $e->kind);
            $this->assertStringContainsString('ocupado', $e->getMessage());
        }
        $this->assertSame(0, $imap->opens);

        $held->release();
        $guardedImap->open('a@example.invalid', 'certa')->logout();
        $this->assertSame(1, $imap->opens);
    }

    /**
     * Review round 2, gap: the inner transport would log in again by itself
     * inside send() after 100 messages (restart threshold). That login now
     * goes through the guard: with the managers' pool full it is not tried.
     */
    public function test_a_restart_after_100_messages_logs_in_again_through_the_guard(): void
    {
        $server = new FakeSmtpStream(acceptAuth: true);
        $mailer = $this->managerMailer('gestora@example.invalid', $server);
        foreach (range(1, 99) as $n) {
            $mailer->raw("m{$n}", fn ($m) => $m->to('cliente@example.invalid')->from('gestora@example.invalid'));
        }
        $this->assertSame(1, $server->authAttempts(), 'one login, the connection reused');

        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'a@example.invalid');
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'b@example.invalid');
        $mailer->raw('m100', fn ($m) => $m->to('cliente@example.invalid')->from('gestora@example.invalid'));
        $this->assertSame(1, $server->authAttempts(), 'no login behind the guard\'s back after the 100th message');

        try {
            $mailer->raw('m101', fn ($m) => $m->to('cliente@example.invalid')->from('gestora@example.invalid'));
            $this->fail('the new connection needs a slot, and the pool is full');
        } catch (MailLoginsExhausted) {
        }
        $this->assertSame(1, $server->authAttempts());
        $this->assertSame(100, count(array_filter($server->commands, fn (string $c) => str_starts_with($c, 'DATA'))));
    }

    /** Review round 2, gap: a connection found dead after 100 s idle is logged in again through the guard. */
    public function test_a_dropped_connection_after_idle_logs_in_again_through_the_guard(): void
    {
        $server = new FakeSmtpStream(acceptAuth: true);
        $mailer = $this->managerMailer('gestora@example.invalid', $server);
        $mailer->raw('m1', fn ($m) => $m->to('cliente@example.invalid')->from('gestora@example.invalid'));
        $this->assertSame(1, $server->authAttempts());

        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'a@example.invalid');
        MailLoginGuard::recordFailure(self::HOST, 'imap', [], 'b@example.invalid');
        $this->travel(101)->seconds();
        $server->failNoop = true;

        try {
            $mailer->raw('m2', fn ($m) => $m->to('cliente@example.invalid')->from('gestora@example.invalid'));
            $this->fail('the reconnect needs a slot, and the pool is full');
        } catch (MailLoginsExhausted) {
        }
        $this->assertSame(1, $server->authAttempts());
        $this->assertContains("NOOP\r\n", $server->commands, 'the idle connection was checked first');
    }

    /** Review round 2, LOW: a login in flight is a short wait for allows()/nextAttemptAt(), never an hour. */
    public function test_a_login_in_flight_is_a_short_wait_not_an_hour(): void
    {
        $this->assertNotNull(MailLoginGuard::reserve(self::HOST, 'smtp:default', self::PLATFORM));

        $this->assertTrue(MailLoginGuard::allows(self::HOST, self::PLATFORM, 'platform'));
        $this->assertFalse(MailCircuitBreaker::shouldPostpone(), 'the scheduler does not postpone for a login in flight');
        $this->assertEqualsWithDelta(now()->addSeconds(120)->timestamp, MailLoginGuard::nextAttemptAt(self::HOST, self::PLATFORM, 'platform')->timestamp, 2);
    }
}
