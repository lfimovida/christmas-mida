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
 *
 * LF-100510 — with $host it is the breaker of THAT server (a manager's own
 * SMTP, Mail::build): only a connection failure arms it; a refused password
 * is her account's (MailLoginGuard) and leaves the server's breaker alone.
 */
final class CircuitBreakerTransport implements TransportInterface
{
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly string $mailer = 'default',
        private readonly ?string $host = null,
        private readonly ?float $timeout = null,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return $this->guarded(fn () => $this->inner->send($message, $envelope));
    }

    /**
     * LF-100510: the «ligar caixa» test (SmtpMailerFactory::verify) behind the
     * same breaker: with her server down it does not connect.
     */
    public function probe(): void
    {
        if ($this->inner instanceof LoginGuardTransport) {
            $this->guarded(fn () => $this->inner->probe());
        }
    }

    private function guarded(\Closure $attempt): mixed
    {
        if (($until = MailCircuitBreaker::downUntil($this->host)) !== null) {
            throw new MailServerUnavailable($until, $this->reason());
        }

        // Meio-aberto (falha recente, disjuntor já expirado): só um envio de
        // cada vez prova o servidor; os outros falham logo em vez de prenderem
        // um worker do Apache ao mesmo timeout. Sem falha recente não há
        // cadeado nenhum.
        $probing = false;
        if (MailCircuitBreaker::recovering($this->host)) {
            if (! MailCircuitBreaker::claimProbe($this->mailer, $this->host, $this->timeout)) {
                throw new MailServerUnavailable(null, $this->reason());
            }
            $probing = true;
        }

        try {
            $result = $attempt();
            if ($probing) {
                MailCircuitBreaker::recovered($this->host);
            }

            return $result;
        } catch (\Throwable $e) {
            if (MailCircuitBreaker::isConnectionFailure($e)) {
                MailCircuitBreaker::trip($e, ['mailer' => $this->mailer], $this->host);
            } elseif ($this->host === null && MailCircuitBreaker::isAuthRefusal($e)) {
                MailCircuitBreaker::tripAuth($e, ['mailer' => $this->mailer]);
            } elseif ($e instanceof MailLoginsExhausted) {
                // Not attempted (hourly cap on failed logins): the server was not asked.
            } elseif ($probing) {
                // Respondeu (p.ex. recusou o destinatário): o servidor está lá.
                MailCircuitBreaker::recovered($this->host);
            }

            throw $e;
        } finally {
            if ($probing) {
                MailCircuitBreaker::releaseProbe($this->host);
            }
        }
    }

    /** A manager's server is only ever armed by a connection failure. */
    private function reason(): string
    {
        return $this->host === null ? MailCircuitBreaker::reason() : MailCircuitBreaker::REASON;
    }

    public function inner(): TransportInterface
    {
        return $this->inner;
    }

    public function host(): ?string
    {
        return $this->host;
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}
