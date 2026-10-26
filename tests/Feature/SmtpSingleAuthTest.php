<?php

namespace Tests\Feature;

use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\LoginGuardTransport;
use App\Support\MailLoginGuard;
use App\Support\MailCircuitBreaker;
use App\Support\SmtpAuthMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Auth\AuthenticatorInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\TestCase;

/**
 * LF-100519 — one SMTP authentication method per send.
 *
 * The mail host bans the source IP after 5 failed logins in an hour. With
 * symfony/mailer's default authenticators a single send with a refused
 * password tried LOGIN and then PLAIN: two failed logins. The platform now
 * tries exactly one method, chosen by MAIL_AUTH_MODE.
 */
class SmtpSingleAuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'host' => 'fake.example.invalid',
                'port' => 465,
                'username' => 'testes@example.invalid',
                'password' => 'wrong-password',
                'timeout' => 1,
                'auth_mode' => 'login',
            ],
        ]);
        Mail::forgetMailers();
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::DOWN_KEY);
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::CAUSE_KEY);
        \App\Support\MailGuardStore::cache()->forget(MailCircuitBreaker::RECOVERING_KEY);
        MailLoginGuard::reset('fake.example.invalid');
    }

    /** Swaps the socket of the configured SMTP mailer for the scripted server. */
    private function plugFakeServer(FakeSmtpStream $server, string $mailer = 'smtp'): EsmtpTransport
    {
        $transport = Mail::mailer($mailer)->getSymfonyTransport();
        $this->assertInstanceOf(CircuitBreakerTransport::class, $transport);
        $guard = $transport->inner();
        $this->assertInstanceOf(LoginGuardTransport::class, $guard);
        $inner = $guard->inner();
        $this->assertInstanceOf(EsmtpTransport::class, $inner);

        $stream = new \ReflectionProperty(SmtpTransport::class, 'stream');
        $stream->setValue($inner, $server);

        return $inner;
    }

    /** @return list<AuthenticatorInterface> */
    private function authenticatorsOf(EsmtpTransport $transport): array
    {
        return (new \ReflectionProperty(EsmtpTransport::class, 'authenticators'))->getValue($transport);
    }

    public function test_a_refused_password_costs_exactly_one_login_attempt_and_arms_the_breaker(): void
    {
        $server = new FakeSmtpStream(advertisedAuth: 'PLAIN LOGIN', acceptAuth: false);
        $this->plugFakeServer($server);

        try {
            Mail::raw('x', fn ($m) => $m->to('a@example.invalid'));
            $this->fail('the send should have failed with 535');
        } catch (TransportException $e) {
            $this->assertSame(535, $e->getCode());
            $this->assertStringContainsString('"LOGIN"', $e->getMessage());
            $this->assertStringNotContainsString('PLAIN', $e->getMessage(), 'PLAIN was never tried');
        }

        $this->assertSame(1, $server->authAttempts(), 'one AUTH per send, even though the server advertises two methods');
        $this->assertSame(MailCircuitBreaker::CAUSE_AUTH, MailCircuitBreaker::cause(), 'the 535 armed the breaker (step a)');

        // The next send in the same hour does not even open a socket.
        $before = count($server->commands);
        try {
            Mail::raw('y', fn ($m) => $m->to('b@example.invalid'));
        } catch (TransportException $e) {
            $this->assertSame(MailCircuitBreaker::REASON_AUTH, $e->getMessage());
        }
        $this->assertSame($before, count($server->commands));
        $this->assertSame(1, $server->authAttempts());
    }

    public function test_the_method_is_configurable_and_a_good_password_goes_through(): void
    {
        config(['mail.mailers.smtp.auth_mode' => 'plain']);
        Mail::forgetMailers();
        $server = new FakeSmtpStream(advertisedAuth: 'PLAIN LOGIN', acceptAuth: true);
        $inner = $this->plugFakeServer($server);

        $this->assertCount(1, $this->authenticatorsOf($inner));
        $this->assertInstanceOf(PlainAuthenticator::class, $this->authenticatorsOf($inner)[0]);

        Mail::raw('x', fn ($m) => $m->to('a@example.invalid'));

        $this->assertSame(1, $server->authAttempts());
        $this->assertStringStartsWith('AUTH PLAIN ', $server->commands[array_search(true, array_map(fn ($c) => str_starts_with($c, 'AUTH '), $server->commands), true)]);
        $this->assertFalse(MailCircuitBreaker::isDown());
    }

    public function test_an_unknown_mode_falls_back_to_login_with_a_warning(): void
    {
        Log::spy();
        $this->assertSame('login', SmtpAuthMode::resolve('ntlm'));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx) => str_contains($m, 'MAIL_AUTH_MODE') && $ctx['mode'] === 'ntlm')->once();

        $this->assertSame('login', SmtpAuthMode::resolve(null), 'an empty Coolify variable keeps the default');
        $this->assertSame('login', SmtpAuthMode::resolve(''));
        $this->assertSame('cram-md5', SmtpAuthMode::resolve(' CRAM-MD5 '));
        $this->assertSame(['login', 'plain', 'cram-md5', 'xoauth2'], SmtpAuthMode::known());
    }

    /** The managers' own SMTP (Mail::build, LF-100372) gets the same single method. */
    public function test_an_on_demand_mailer_also_uses_a_single_authenticator(): void
    {
        $mailer = Mail::build(\App\Services\ProcessEmail\ProcessEmailSender::smtpConfig('gestora@example.invalid', 'secret'));
        $transport = $mailer->getSymfonyTransport();
        // LF-100510: behind the breaker of HER server, not the platform's.
        $this->assertInstanceOf(CircuitBreakerTransport::class, $transport);
        $this->assertSame(config('process_email.smtp.host'), $transport->host());
        $transport = $transport->inner();
        $this->assertInstanceOf(LoginGuardTransport::class, $transport, 'and inside the hourly cap on failed logins');
        $this->assertSame('smtp:mailbox', (new \ReflectionProperty(LoginGuardTransport::class, 'path'))->getValue($transport));
        $transport = $transport->inner();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        $authenticators = $this->authenticatorsOf($transport);
        $this->assertCount(1, $authenticators);
        $this->assertInstanceOf(LoginAuthenticator::class, $authenticators[0]);
    }

    /** Without the override symfony/mailer would try every method: this is what the test server would see. */
    public function test_the_default_symfony_behaviour_would_cost_two_logins(): void
    {
        $server = new FakeSmtpStream(advertisedAuth: 'PLAIN LOGIN', acceptAuth: false);
        $transport = new EsmtpTransport('fake.example.invalid', 465, true);
        $transport->setUsername('u')->setPassword('p');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $server);

        try {
            $email = (new \Symfony\Component\Mime\Email())->from('a@example.invalid')->to('b@example.invalid')->text('x');
            $transport->send($email);
        } catch (TransportException $e) {
            $this->assertSame(535, $e->getCode());
        }

        $this->assertSame(2, $server->authAttempts(), 'LOGIN then PLAIN: the two failed logins of 8 Oct');
    }
}
