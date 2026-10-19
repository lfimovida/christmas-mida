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
 * against the host and the account (username) in MailLoginGuard, and above
 * either hourly cap the send is not attempted at all (MailLoginsExhausted).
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
        $this->assertAllowed();

        try {
            return $this->inner->send($message, $envelope);
        } catch (\Throwable $e) {
            $this->countIfRefused($e);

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
        $this->assertAllowed();

        try {
            $this->inner->start();
            $this->inner->stop();
        } catch (\Throwable $e) {
            $this->countIfRefused($e);

            throw $e;
        }
    }

    private function assertAllowed(): void
    {
        if (! MailLoginGuard::allows($this->host, $this->username)) {
            MailLoginGuard::denied($this->host, $this->path, username: $this->username);

            throw new MailLoginsExhausted(MailLoginGuard::nextAttemptAt($this->host, $this->username)?->toIso8601String());
        }
    }

    private function countIfRefused(\Throwable $e): void
    {
        if (MailCircuitBreaker::isAuthRefusal($e)) {
            MailLoginGuard::recordFailure($this->host, $this->path, ['code' => $e->getCode()], $this->username);
        }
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
