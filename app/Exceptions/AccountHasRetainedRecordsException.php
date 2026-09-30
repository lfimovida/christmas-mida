<?php

namespace App\Exceptions;

/**
 * LF-100432 — tentativa de apagar uma conta que tem comissões, recibos,
 * pagamentos ou processos de clientes (ver App\Support\AccountDeletionGuard).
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

    public const MESSAGE = 'Não é possível eliminar a sua conta: tem comissões, recibos, pagamentos ou processos de clientes '
        . 'que a L&F é obrigada por lei a conservar. Para desativar a conta ou exercer os seus direitos sobre os seus dados, '
        . 'contacte a administração.';
}
