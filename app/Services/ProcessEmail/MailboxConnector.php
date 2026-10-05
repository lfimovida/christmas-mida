<?php

namespace App\Services\ProcessEmail;

/**
 * Abre uma sessão numa caixa. Ligado no contentor ao ImapConnector; os testes
 * do poller trocam-no por um falso.
 */
interface MailboxConnector
{
    /** @throws MailboxException */
    public function open(string $email, string $password): MailboxSession;
}
