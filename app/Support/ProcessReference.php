<?php

namespace App\Support;

/**
 * A forma de uma referência a um processo, num só sítio: a pesquisa da Mida
 * (MidaToolRegistry::findProcessByReference) e o lembrete do manual
 * (MidaSystemPrompt::howToHint) leem as mesmas regras. Antes eram duas listas
 * de expressões, e «Onde está o 5011?» era um processo para uma e uma
 * pergunta de «como usar» para a outra (revisão 3 do #793).
 */
final class ProcessReference
{
    /**
     * Prefixos com que se fala do processo: «GC 5011», «processo nº 5011»,
     * «Processo N° GC 5011» (o ° é o que a própria plataforma imprime),
     * «#5011», «Processo nº: 5011».
     */
    public const PREFIX = '/^(?:(?:gc|processo|proc\.?|n\.?\s*[º°o]\.?|nr\.?|numero|número)\s*|[#:]\s*)+/iu';

    /** Um número ou código de processo depois de tirado o prefixo. */
    public const TOKEN = '[A-Za-z0-9][A-Za-z0-9.\-\/]*';

    /** A referência sem prefixo nem pontuação final, ou '' quando não tem a forma de uma. */
    public static function normalize(mixed $reference): string
    {
        $reference = (string) preg_replace(self::PREFIX, '', trim((string) $reference));
        $reference = rtrim($reference, " \t.,;:!?");

        return preg_match('/^'.self::TOKEN.'$/', $reference) ? $reference : '';
    }

    /**
     * O texto aponta um processo concreto? Um token que a pesquisa aceitaria
     * como número ou código — 3+ algarismos seguidos (5011, LFS.10.123), um
     * código com hífen ou ponto e algarismos (ABC-123, lfs.10.4), «#5011» —
     * ou «o processo / a proposta do(a) cliente …».
     */
    public static function mentionedIn(?string $text): bool
    {
        $text = (string) $text;
        if (preg_match('/(?:processos?|propostas?)\s+d[oa]s?\s+(?:cliente|titular|tomador|segurad[oa])/iu', $text)) {
            return true;
        }
        if (preg_match('/#\s*\d/u', $text)) {
            return true;
        }
        if (! preg_match_all('/'.self::TOKEN.'/u', $text, $matches)) {
            return false;
        }
        foreach ($matches[0] as $token) {
            $token = rtrim($token, '.-/');
            if ($token === '' || self::normalize($token) === '') {
                continue;
            }
            if (preg_match('/\d{3,}/', $token) || preg_match('/[A-Za-z0-9][.\-\/][A-Za-z0-9]/', $token) && preg_match('/\d/', $token)) {
                return true;
            }
        }

        return false;
    }
}
