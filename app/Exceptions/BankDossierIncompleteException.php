<?php

namespace App\Exceptions;

/**
 * A send to the banks asked for documents whose files could not be included
 * (missing on disk, or impossible to decrypt).
 *
 * The rule (LF-1119, following Francisco's 28/08 feedback on process 240,
 * where 12 of 20 selected documents were silently left out): the bank must
 * NEVER receive a silently incomplete dossier. The send is blocked and the
 * Gestora is told exactly which files are unavailable, so she can re-upload
 * them or deliberately take them out of the selection.
 *
 * The exception message IS the GC-facing PT text — the scheduled-send command
 * stores whatever the failure said into the row's `error` column, so wording
 * it here keeps the manual toast and the scheduled record identical.
 */
class BankDossierIncompleteException extends \RuntimeException
{
    /** Show at most this many filenames before collapsing into "e mais N". */
    private const MAX_LISTED = 8;

    /** @param array<int, string> $missingFiles presentation names of the files that could not be included */
    public function __construct(public readonly array $missingFiles)
    {
        parent::__construct(self::messageFor($missingFiles));
    }

    /** @param array<int, string> $missing */
    public static function messageFor(array $missing): string
    {
        $count = count($missing);
        $listed = array_slice($missing, 0, self::MAX_LISTED);
        $list = implode(', ', $listed)
            . ($count > self::MAX_LISTED ? ' … e mais ' . ($count - self::MAX_LISTED) : '');

        $head = $count === 1
            ? 'Envio bloqueado: 1 dos documentos selecionados não está disponível no servidor'
            : 'Envio bloqueado: ' . $count . ' dos documentos selecionados não estão disponíveis no servidor';

        return $head . ' (' . $list . '). O banco receberia um dossier incompleto — '
            . 'volta a carregar estes ficheiros, ou retira-os da seleção se for para enviar sem eles, '
            . 'e tenta de novo.';
    }
}
