<?php

namespace App\Services\ProcessEmail;

/** Abre uma sessão IMAP no servidor da configuração (nunca num escolhido por quem liga). */
class ImapConnector implements MailboxConnector
{
    public function open(string $email, string $password): MailboxSession
    {
        $client = new ImapClient(
            host: (string) config('process_email.imap.host'),
            port: (int) config('process_email.imap.port'),
            verifyTls: (bool) config('process_email.tls_verify'),
            timeout: max(5, (int) config('process_email.timeout')),
            maxLiteralBytes: (int) config('process_email.max_message_bytes') + 1024 * 1024,
            // LF-100454: só a leitura na hora (MailboxLiveReader) a põe.
            deadline: config('process_email.live_deadline') !== null ? (float) config('process_email.live_deadline') : null,
        );

        $client->connect();
        try {
            $client->login($email, $password);
        } catch (\Throwable $e) {
            $client->logout();
            throw $e;
        }

        return $client;
    }
}
