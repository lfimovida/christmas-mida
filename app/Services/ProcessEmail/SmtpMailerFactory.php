<?php

namespace App\Services\ProcessEmail;

use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\LoginGuardTransport;
use App\Mail\Transport\MailLoginsExhausted;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/**
 * O mailer SMTP da caixa de uma gestora. Uma classe à parte só para os testes
 * poderem trocar o transporte (o Mail::fake() não constrói mailers).
 */
class SmtpMailerFactory
{
    public function make(string $email, string $password): Mailer
    {
        return Mail::build(ProcessEmailSender::smtpConfig($email, $password));
    }

    /**
     * O teste de ligação ao guardar a caixa: liga, negoceia o TLS e autentica,
     * sem enviar nada.
     *
     * @throws MailboxException
     */
    public function verify(string $email, string $password): void
    {
        $transport = $this->make($email, $password)->getSymfonyTransport();

        try {
            // LF-100510: behind her server's breaker — with it down the test
            // does not connect (and a connection failure here arms it).
            if ($transport instanceof CircuitBreakerTransport) {
                $transport->probe();

                return;
            }
            // LF-100519: the test login counts for the hourly cap like any other.
            if ($transport instanceof LoginGuardTransport) {
                $transport->probe();

                return;
            }
            if (! $transport instanceof SmtpTransport) {
                return;
            }
            $transport->start();
            $transport->stop();
        } catch (MailLoginsExhausted $e) {
            throw new MailboxException(MailboxException::THROTTLED, 'SMTP: ' . $e->getMessage(), $e);
        } catch (TransportExceptionInterface $e) {
            $auth = preg_match('/\b(535|534|530)\b|authenticat/i', $e->getMessage()) === 1;

            throw new MailboxException($auth ? MailboxException::AUTH : MailboxException::CONNECTION, 'SMTP: ' . $e->getMessage(), $e);
        }
    }
}
