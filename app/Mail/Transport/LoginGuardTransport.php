<?php

namespace App\Mail\Transport;

use App\Support\MailCircuitBreaker;
use App\Support\MailLoginGuard;
use Symfony\Component\Mailer\Envelope;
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
 * accepted it; the message itself goes out after that, outside the slot. A
 * refusal that still happens inside send() (a reconnect after the ping or the
 * restart threshold) is counted without a slot.
 */
final class LoginGuardTransport implements TransportInterface
{
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $host,
        private readonly string $path = 'smtp',
        private readonly string $username = '',
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->login();

        try {
            return $this->inner->send($message, $envelope);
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

    /** Connect and authenticate inside a MailLoginGuard slot (a no-op when already connected). */
    private function login(): void
    {
        if (! $this->inner instanceof SmtpTransport) {
            return;
        }

        $slot = MailLoginGuard::reserve($this->host, $this->path, $this->username);
        if ($slot === null) {
            MailLoginGuard::denied($this->host, $this->path, username: $this->username);

            throw new MailLoginsExhausted(MailLoginGuard::nextAttemptAt($this->host, $this->username, MailLoginGuard::poolFor($this->path))?->toIso8601String());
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
