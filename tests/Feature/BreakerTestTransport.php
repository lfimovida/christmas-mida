<?php

namespace Tests\Feature;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * LF-100506 — transporte falso dos testes do disjuntor: conta as tentativas e
 * simula o servidor de email (recusa de ligação, timeout, 421, 550, 535, pendurado).
 */
class BreakerTestTransport implements TransportInterface
{
    public string $mode = 'ok';
    public int $calls = 0;
    public float $hangSeconds = 0.0;
    /** @var array<int, float> */
    public array $startedAt = [];
    /** Corre dentro da primeira tentativa (uma vez). */
    public ?\Closure $during = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->calls++;
        $this->startedAt[] = microtime(true);

        // Um segundo envio «ao mesmo tempo»: corre enquanto este está a ligar.
        if ($this->during) {
            $during = $this->during;
            $this->during = null;
            $during();
        }

        return match ($this->mode) {
            'connect_fail' => throw new TransportException('Connection could not be established with host "mail.example.invalid:465": stream_socket_client(): Connection refused'),
            'timeout' => throw new TransportException('Connection to "mail.example.invalid:465" timed out.'),
            'greeting_421' => throw new UnexpectedResponseException('Expected response code "220" but got code "421", with message "421 Service not available".', 421),
            'empty_response' => throw new UnexpectedResponseException('Expected response code "250" but got empty code.', 0),
            'reject_550' => throw new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 User unknown".', 550),
            'auth_535' => throw new TransportException('Failed to authenticate on SMTP server with username "x" using the following authenticators: "LOGIN".', 535),
            'hang' => $this->hang($message, $envelope),
            default => new SentMessage($message, $envelope ?? Envelope::create($message)),
        };
    }

    private function hang(RawMessage $message, ?Envelope $envelope): SentMessage
    {
        usleep((int) ($this->hangSeconds * 1_000_000));

        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }

    public function __toString(): string
    {
        return 'lf-breaker-test://';
    }
}
