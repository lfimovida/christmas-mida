<?php

namespace App\Services\ProcessEmail;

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
        if (! $transport instanceof SmtpTransport) {
            return;
        }

        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface $e) {
            $auth = preg_match('/\b(535|534|530)\b|authenticat/i', $e->getMessage()) === 1;

            throw new MailboxException($auth ? MailboxException::AUTH : MailboxException::CONNECTION, 'SMTP: ' . $e->getMessage(), $e);
        }
    }
}
