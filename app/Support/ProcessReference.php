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
     * Unidades que fazem de um número uma quantidade e não um processo:
     * «120 minutos», «100 dias», «1500 euros», «5000 km».
     */
    private const UNIT = '/^\s*(?:minutos?|min|horas?|dias?|semanas?|m[eê]s|meses|anos?|€|euros?|%|km|m2|m²)(?![\p{L}\d])/iu';

    /**
     * O texto aponta um processo concreto? (revisão 4 do #793)
     *  - «processo», «proposta», «proc.», «GC», «nº», «n.º», «#» seguidos de
     *    um número de qualquer tamanho («processo 12», «proposta nº 7»);
     *  - «o processo / a proposta do(a) cliente …»;
     *  - um código com letras, algarismos e hífen ou ponto (ABC-123, LFS.10.4);
     *  - um número solto com 4+ algarismos que não seja um ano (1900–2099)
     *    nem uma quantidade («120 minutos», «2026», «100 dias» não são).
     */
    public static function mentionedIn(?string $text): bool
    {
        $text = (string) $text;
        if (preg_match('/(?:processos?|propostas?)\s+d[oa]s?\s+(?:cliente|titular|tomador|segurad[oa])/iu', $text)) {
            return true;
        }
        $keyword = '(?:\b(?:processos?|propostas?|proc\.?|gc|nr\.?|n\.?\s*[º°]\.?)|#)';
        $number = '(?:\s*(?:n\.?\s*[º°o]\.?|nr\.?|n[úu]mero|gc|:))*\s*\d';
        if (preg_match('/'.$keyword.$number.'/iu', $text)) {
            return true;
        }
        if (! preg_match_all('/'.self::TOKEN.'/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        foreach ($matches[0] as [$token, $offset]) {
            $token = rtrim($token, '.-/');
            if ($token === '' || self::normalize($token) === '' || ! preg_match('/\d/', $token)) {
                continue;
            }
            if (preg_match('/[A-Za-z]/', $token) && preg_match('/[.\-\/]/', $token)) {
                return true;
            }
            if (! preg_match('/^\d+$/', $token) || strlen($token) < 4) {
                continue;
            }
            $year = strlen($token) === 4 && (int) $token >= 1900 && (int) $token <= 2099;
            if (! $year && ! preg_match(self::UNIT, substr($text, $offset + strlen($token)))) {
                return true;
            }
        }

        return false;
    }
}
