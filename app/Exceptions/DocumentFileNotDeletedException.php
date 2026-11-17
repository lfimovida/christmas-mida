<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * LF-100657 — um disco recusou apagar o ficheiro de um documento (os discos
 * não lançam: devolvem false). Quem apaga um processo inteiro desfaz a
 * transação em vez de apagar as linhas e deixar ficheiros sem dono no disco.
 */
class DocumentFileNotDeletedException extends RuntimeException
{
    public const MESSAGE = 'Não foi possível apagar um ficheiro deste processo, por isso o processo não foi eliminado. Tente novamente; se voltar a acontecer, contacte o suporte.';

    public function __construct(public readonly int $documentId)
    {
        parent::__construct(self::MESSAGE);
    }
}
