<?php

namespace App\Mail\Transport;

use App\Support\MailCircuitBreaker;
use App\Support\MailLoginGuard;
use Illuminate\Support\Carbon;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * LF-100519 — wraps every SMTP transport the mail manager builds (configured
 * mailers AND the managers' own SMTP via Mail::build): a refused login counts
 * in MailLoginGuard, and when a cap is full the send is not attempted at all
 * (MailLoginsExhausted).
 *
 * LF-100521 — the login (connect + AUTH, SmtpTransport::start()) takes a slot
 * in MailLoginGuard BEFORE it runs, and gives it back once the server has
 * accepted it; the message itself goes out after that, outside the slot.
 * Every login goes through that slot, reconnects included: the inner
 * transport's own reconnects inside send() (the NOOP ping after
 * PING_AFTER_SECONDS idle, the restart after RESTART_AFTER_MESSAGES) are
 * switched off and done here instead, so a dropped or restarted connection
 * is logged in again by login(), never by Symfony on its own. A connection
 * that is still up needs no slot.
 */
final class LoginGuardTransport implements TransportInterface
{
    /** Symfony's defaults, now applied here (see the class doc). */
    public const PING_AFTER_SECONDS = 100;

    public const RESTART_AFTER_MESSAGES = 100;

    private int $sentSinceLogin = 0;

    private ?Carbon $lastSentAt = null;

    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $host,
        private readonly string $path = 'smtp',
        private readonly string $username = '',
    ) {
        if ($inner instanceof SmtpTransport) {
            $inner->setPingThreshold(PHP_INT_MAX);
            $inner->setRestartThreshold(PHP_INT_MAX);
        }
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->keepAlive();
        $this->login();

        try {
            $sent = $this->inner->send($message, $envelope);
            $this->sentSinceLogin++;
            $this->lastSentAt = now();

            return $sent;
        } catch (\Throwable $e) {
            if (MailCircuitBreaker::isAuthRefusal($e)) {
                MailLoginGuard::recordFailure($this->host, $this->path, ['code' => $e->getCode()], $this->username);
            }

            throw $e;
        }
    }

    /**
     * The «ligar caixa» test (SmtpMailerFactory::verify): connect, negotiate
     * TLS and authenticate, send nothing. Same cap, same counting.
     */
    public function probe(): void
    {
        if (! $this->inner instanceof SmtpTransport) {
            return;
        }
        $this->login();
        $this->inner->stop();
    }

    /**
     * What Symfony would do inside send(), done before login() so that a new
     * connection always takes a slot: after PING_AFTER_SECONDS idle a NOOP
     * (a dead connection is closed), after RESTART_AFTER_MESSAGES a fresh one.
     */
    private function keepAlive(): void
    {
        if (! $this->inner instanceof SmtpTransport || ! $this->started()) {
            return;
        }
        if ($this->sentSinceLogin >= self::RESTART_AFTER_MESSAGES) {
            $this->inner->stop();

            return;
        }
        if ($this->lastSentAt !== null && $this->lastSentAt->diffInSeconds(now(), true) > self::PING_AFTER_SECONDS) {
            try {
                $this->inner->executeCommand("NOOP\r\n", [250]);
            } catch (TransportExceptionInterface) {
                $this->inner->stop();
            }
        }
    }

    /** Connect and authenticate inside a MailLoginGuard slot (nothing to do when already connected). */
    private function login(): void
    {
        if (! $this->inner instanceof SmtpTransport || $this->started()) {
            return;
        }

        $slot = MailLoginGuard::reserve($this->host, $this->path, $this->username);
        if ($slot === null) {
            $busy = MailLoginGuard::lastDenialWasBusy();
            MailLoginGuard::denied($this->host, $this->path, username: $this->username);

            throw new MailLoginsExhausted(MailLoginGuard::nextAttemptAt($this->host, $this->username, MailLoginGuard::poolFor($this->path))?->toIso8601String(), $busy);
        }

        try {
            $this->inner->start();
        } catch (\Throwable $e) {
            if (MailCircuitBreaker::isAuthRefusal($e)) {
                MailLoginGuard::refused($this->host, $slot, $this->path, ['code' => $e->getCode()], $this->username);
            } else {
                MailLoginGuard::released($this->host, $slot, $this->path, $this->username);
            }

            throw $e;
        }
        MailLoginGuard::released($this->host, $slot, $this->path, $this->username);
        $this->sentSinceLogin = 0;
        $this->lastSentAt = now();
    }

    /** SmtpTransport keeps its connection state private. */
    private function started(): bool
    {
        return (bool) \Closure::bind(fn (SmtpTransport $t): bool => $t->started, null, SmtpTransport::class)($this->inner);
    }

    public function inner(): TransportInterface
    {
        return $this->inner;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}
