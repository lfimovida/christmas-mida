<?php

namespace App\Exceptions;

/**
 * LF-100432 — tentativa de apagar uma conta ligada a registos que têm de
 * ficar (ver App\Support\AccountDeletionGuard).
 *
 * A mensagem É o texto em pt-PT que o utilizador lê no perfil.
 */
class AccountHasRetainedRecordsException extends \RuntimeException
{
    /** @param  list<string>  $records */
    public function __construct(public readonly array $records)
    {
        parent::__construct(self::MESSAGE);
    }

    public const MESSAGE = 'Não é possível eliminar a sua conta: está ligada a registos que a L&F tem de conservar '
        . '(comissões, recibos, pagamentos, processos de clientes ou registos de outras pessoas). '
        . 'Para desativar a conta ou exercer os seus direitos sobre os seus dados, contacte a administração.';
}
