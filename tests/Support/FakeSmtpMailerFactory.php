<?php

namespace Tests\Support;

use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\SmtpMailerFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * O SMTP da gestora nos testes: um mailer com transporte em memória (o
 * MessageSending do Laravel continua a disparar) e um teste de ligação que
 * aceita só a palavra-passe certa.
 */
class FakeSmtpMailerFactory extends SmtpMailerFactory
{
    /** @var array<string, string> email => palavra-passe */
    public array $passwords = [];

    public ?Mailer $last = null;

    /** @var array<int, array{email: string, password: string}> */
    public array $made = [];

    public function make(string $email, string $password): Mailer
    {
        $this->made[] = ['email' => $email, 'password' => $password];

        return $this->last = Mail::build(['transport' => 'array']);
    }

    public function verify(string $email, string $password): void
    {
        if (($this->passwords[mb_strtolower($email)] ?? null) !== $password) {
            throw new MailboxException(MailboxException::AUTH, 'SMTP 535');
        }
    }

    /** @return array<int, \Symfony\Component\Mailer\SentMessage> */
    public function sent(): array
    {
        /** @var TransportInterface $transport */
        $transport = $this->last?->getSymfonyTransport();

        return $transport ? $transport->messages()->all() : [];
    }
}
