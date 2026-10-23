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
 *
 * LF-100519 — a refused authentication (535) arms it for an hour: the mail
 * host bans the IP after 5 failed logins in an hour.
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
            throw new MailServerUnavailable($until, MailCircuitBreaker::reason());
        }

        // Meio-aberto (falha recente, disjuntor já expirado): só um envio de
        // cada vez prova o servidor; os outros falham logo em vez de prenderem
        // um worker do Apache ao mesmo timeout. Sem falha recente não há
        // cadeado nenhum.
        $probing = false;
        if (MailCircuitBreaker::recovering()) {
            if (! MailCircuitBreaker::claimProbe($this->mailer)) {
                throw new MailServerUnavailable(null, MailCircuitBreaker::reason());
            }
            $probing = true;
        }

        try {
            $sent = $this->inner->send($message, $envelope);
            if ($probing) {
                MailCircuitBreaker::recovered();
            }

            return $sent;
        } catch (\Throwable $e) {
            if (MailCircuitBreaker::isConnectionFailure($e)) {
                MailCircuitBreaker::trip($e, ['mailer' => $this->mailer]);
            } elseif (MailCircuitBreaker::isAuthRefusal($e)) {
                MailCircuitBreaker::tripAuth($e, ['mailer' => $this->mailer]);
            } elseif ($e instanceof MailLoginsExhausted) {
                // Not attempted (hourly cap on failed logins): the server was not asked.
            } elseif ($probing) {
                // Respondeu (p.ex. recusou o destinatário): o servidor está lá.
                MailCircuitBreaker::recovered();
            }

            throw $e;
        } finally {
            if ($probing) {
                MailCircuitBreaker::releaseProbe();
            }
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
