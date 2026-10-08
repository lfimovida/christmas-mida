<?php

namespace App\Mail\Transport;

use App\Support\MailCircuitBreaker;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * LF-100506 — envolve o transporte de um mailer configurado: com o disjuntor
 * armado não liga (lança MailServerUnavailable); uma falha de ligação do
 * transporte arma-o e segue para quem chamou, como antes.
 */
final class CircuitBreakerTransport implements TransportInterface
{
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $mailer = 'default',
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (($until = MailCircuitBreaker::downUntil()) !== null) {
            throw new MailServerUnavailable($until);
        }

        try {
            return $this->inner->send($message, $envelope);
        } catch (\Throwable $e) {
            if (MailCircuitBreaker::isConnectionFailure($e)) {
                MailCircuitBreaker::trip($e, ['mailer' => $this->mailer]);
            }

            throw $e;
        }
    }

    public function inner(): TransportInterface
    {
        return $this->inner;
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}
