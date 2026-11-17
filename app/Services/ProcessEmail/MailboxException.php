<?php

namespace App\Services\ProcessEmail;

use RuntimeException;

/**
 * Uma falha a falar com a caixa de email. O código diz de que espécie é, e é
 * ele (nunca a mensagem, que pode citar o servidor) que fica na linha da caixa
 * e no ecrã.
 */
class MailboxException extends RuntimeException
{
    /** O servidor recusou o utilizador ou a palavra-passe. */
    public const AUTH = 'auth';

    /** Não houve ligação (rede, DNS, TLS, tempo esgotado). */
    public const CONNECTION = 'connection';

    /** O servidor respondeu algo que não esperávamos. */
    public const PROTOCOL = 'protocol';

    /** A palavra-passe guardada já não se decifra (APP_KEY rodada). */
    public const CREDENTIAL = 'credential';

    /**
     * LF-100519: the login was not attempted — the host, or this account on
     * it, already refused this hour's maximum of logins (MailLoginGuard). Neither a refusal nor a
     * connection failure: the mailbox waits for the window, counting nothing.
     */
    public const THROTTLED = 'throttled';

    public function __construct(public readonly string $kind, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $kind, 0, $previous);
    }

    public function isAuth(): bool
    {
        return $this->kind === self::AUTH || $this->kind === self::CREDENTIAL;
    }
}
