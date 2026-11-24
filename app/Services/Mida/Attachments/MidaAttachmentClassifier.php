<?php

namespace App\Services\Mida\Attachments;

/**
 * LF-1661 — o tipo provável de um documento enviado no chat, a partir do texto
 * extraído no servidor. Heurística de palavras-chave: serve para o prompt
 * («tipo provável») e para o LF-1662 sugerir onde arquivar, nunca para decidir
 * acessos. A única decisão que pesa é looksLikeCitizenCard(): na dúvida, é CC
 * (decisão D5 b — o CC só se lê com o consentimento do titular assinado).
 */
final class MidaAttachmentClassifier
{
    public const TYPES = [
        'cc' => 'Cartão de Cidadão',
        'payslip' => 'recibo de vencimento',
        'irs' => 'declaração/nota de IRS',
        'caderneta' => 'caderneta predial',
        'contract' => 'contrato',
        'other' => 'outro documento',
    ];

    /** Um CC é um cartão: frente e verso cabem em 2 páginas e pouco texto. */
    public const CARD_MAX_PAGES = 2;

    /**
     * Texto (dobrado, espaços colapsados) de um cartão lido pelo OCR: a frente e
     * o verso de um CC dão ~400-900 caracteres. Um contrato, uma escritura ou um
     * formulário do banco passam disto.
     */
    public const CARD_MAX_CHARS = 1500;

    /**
     * Rótulos do Cartão de Cidadão (frente/verso), em português e em inglês: o
     * cartão é bilingue, um formulário português não. Expressões sobre o texto
     * dobrado (fold), tolerantes ao OCR (espaços, «n.º», «no», «n°»).
     */
    private const CC_LABELS_PT = [
        '/apelido\s*\(?s\)?/u',
        '/n\W{0,3}[o0º°]?\W{0,3}\s*(do\s*)?documento/u',
        '/data\s*de\s*validade/u',
        '/\bsexo\b/u',
        '/\baltura\b/u',
        '/filiac[a-z]{1,3}/u',
        '/identificac[a-z]{1,3}\s*civil/u',
        '/n\W{0,3}[o0º°]?\W{0,3}\s*utente|n\W{0,3}[o0º°]?\W{0,3}\s*seguranca\s*social/u',
        '/n\W{0,3}[o0º°]?\W{0,3}\s*identificac[a-z]{1,3}\s*fiscal/u',
    ];

    private const CC_LABELS_EN = [
        '/\bsurnames?\b/u',
        '/given\s*names?/u',
        '/document\s*n[o0º°]/u',
        '/date\s*of\s*expiry/u',
        '/\bnationality\b/u',
        '/date\s*of\s*birth/u',
        '/\bsex\b/u',
        '/\bheight\b/u',
        '/\bparents\b/u',
        '/civil\s*id/u',
        '/social\s*security\s*n/u',
        '/tax\s*n[o0º°]/u',
    ];

    /**
     * O CC citado numa frase de um contrato/escritura («portadora do Cartão de
     * Cidadão n.º 12345678», «titular do cartão de cidadão»): não é o cartão.
     */
    private const CITATION = '/\b(?:portador|portadora|titular|detentor|detentora|possuidor|possuidora)(?:es|as)?\s+d[oa]s?\s+'
        .'(?:respetivo\s+|respectivo\s+)?(?:cart\S{1,3}\s*d[eo]\s*cidad\S{1,3}|citizen\s*card|bilhete\s*de\s*identidade)'
        .'(?:\s*(?:com\s*o\s*)?n\W{0,3}[o0º°]?\W{0,3}\s*[0-9][0-9 ]{3,}[a-z0-9 ]{0,6})?/u';

    /** «CARTÃO DE CIDADÃO» (também mal lido: «CARTÄO», «CARTAD DE CIDADAO»), «CITIZEN CARD». */
    private const HEADER = 'cart\\S{1,3}\\s*d[eo]\\s*cidad\\S{1,3}|citizen\\s*card|carte\\s*de\\s*citoyen';

    /**
     * O cabeçalho do cartão como cabeçalho, em qualquer tamanho de página (um CC
     * digitalizado ao lado de um recibo, ou um OCR com ruído, passa dos 1500):
     *  - uma linha que é quase só a frase (até 4 caracteres de ruído de cada
     *    lado; «REPÚBLICA PORTUGUESA» antes e «CITIZEN CARD»/«PORTUGAL»/«PRT»
     *    depois contam);
     *  - ou a frase a ≤ 60 caracteres de «REPÚBLICA PORTUGUESA», «CITIZEN CARD»
     *    ou «IDENTITY CARD», sem um n.º logo a seguir. «PORTUGAL» sozinho não
     *    conta aqui (está em todas as moradas dos contratos).
     * Corre sobre o texto já sem as citações; «Documento de identificação:
     * Cartão de Cidadão n.º …» de um contrato não é cabeçalho.
     */
    private static function cardHeading(string $uncited): bool
    {
        $heading = '/^.{0,4}(?:republica\s*portuguesa\W*)?(?:'.self::HEADER.')(?:\W*(?:citizen\s*card|identity\s*card|portugal|prt))?.{0,4}$/u';
        foreach (preg_split('/\R/u', $uncited) ?: [] as $line) {
            if (preg_match($heading, trim($line))) {
                return true;
            }
        }
        $flat = preg_replace('/\s+/u', ' ', $uncited) ?? '';
        if (! preg_match_all('/(?>'.self::HEADER.')(?!\s*n\W{0,3}[o0º°]?\W{0,3}\s*\d)/u', $flat, $hits, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        foreach ($hits[0] as [$hit, $offset]) {
            $around = mb_strcut($flat, max(0, $offset - 60), 60).' '.mb_strcut($flat, $offset + strlen($hit), 60);
            if (preg_match('/republica\s*portuguesa|citizen\s*card|identity\s*card/u', $around)) {
                return true;
            }
        }

        return false;
    }

    /**
     * O início do MRZ (TD1) com as confusões do OCR («I<PRT», «IDPRT», «IKPRT»,
     * «I«PRT»…), sobre o texto de compact(). Também conta os cartões em
     * MidaAttachmentCitizenCard (LF-1661 M1, L-2): a mesma regra nos dois sítios.
     */
    public const MRZ_START = '/^I[<«KDC]?[<«K]?PRT[A-Z0-9<«]{8,}/mu';

    /** O texto como o MRZ o lê: maiúsculas, sem espaços nem tabs. */
    public static function compact(string $text): string
    {
        return preg_replace('/[ \t]+/', '', strtoupper($text)) ?? '';
    }

    /**
     * Parece um Cartão de Cidadão (decisão D5 b; na dúvida, sim). A visão (fotos
     * e 1.ª página de um digitalizado) é a segunda rede.
     *  - Em qualquer documento: a zona de leitura ótica (MRZ TD1) com as
     *    confusões do OCR — uma linha a começar por `I<PRT`/`IDPRT`/`IKPRT`, ou
     *    duas linhas de 28-32 caracteres [A-Z0-9<] com números e enchimento.
     *    Uma corrida de «<<<<» sozinha (um separador) não chega.
     *  - Em qualquer tamanho: o cabeçalho do cartão como cabeçalho (cardHeading).
     *  - Só num documento do tamanho de um cartão (≤ CARD_MAX_PAGES páginas e
     *    ≤ CARD_MAX_CHARS caracteres): «CARTÃO DE CIDADÃO» mesmo mal lido
     *    («CARTÄO», «CARTAD DE CIDADAO») ou «CITIZEN CARD», fora de uma citação
     *    («portadora do Cartão de Cidadão n.º …»); ou dois rótulos do cartão,
     *    um deles em inglês.
     */
    public static function looksLikeCitizenCard(string $text, ?int $pages = null): bool
    {
        $compact = self::compact($text);
        if (preg_match(self::MRZ_START, $compact)) {
            return true;
        }
        $td1 = preg_match_all('/^(?=[A-Z0-9<«]*\d)(?=[A-Z0-9<«]*[A-Z])[A-Z0-9<«]{28,32}$/mu', $compact, $lines);
        if ($td1 >= 2 && preg_match('/[<«]{2,}|K{4,}/u', implode("\n", $lines[0]))) {
            return true;
        }

        $uncited = preg_replace(self::CITATION, ' ', self::fold($text)) ?? '';
        if (self::cardHeading($uncited)) {
            return true;
        }
        $ascii = preg_replace('/\s+/u', ' ', $uncited) ?? '';
        if (($pages !== null && $pages > self::CARD_MAX_PAGES) || mb_strlen(trim($ascii)) > self::CARD_MAX_CHARS) {
            return false;
        }
        if (preg_match('/'.self::HEADER.'/u', $ascii)) {
            return true;
        }
        $pt = 0;
        $en = 0;
        foreach (self::CC_LABELS_PT as $label) {
            $pt += preg_match($label, $ascii) ? 1 : 0;
        }
        foreach (self::CC_LABELS_EN as $label) {
            $en += preg_match($label, $ascii) ? 1 : 0;
        }

        return $en >= 1 && $pt + $en >= 2;
    }

    public static function detect(string $text, ?int $pages = null): string
    {
        if (self::looksLikeCitizenCard($text, $pages)) {
            return 'cc';
        }
        $ascii = self::fold($text);
        $rules = [
            'payslip' => '/recibo\s+de\s+vencimento|vencimento\s+base|remuneracao\s+(base|liquida|iliquida)|liquido\s+a\s+receber/u',
            'irs' => '/modelo\s*3|declaracao\s+de\s+rendimentos|nota\s+de\s+liquidacao|demonstracao\s+de\s+liquidacao|\birs\b/u',
            'caderneta' => '/caderneta\s+predial|artigo\s+matricial|matriz\s+predial/u',
            'contract' => '/\bcontrato\b|clausula|outorgantes|primeiro\s+outorgante/u',
        ];
        foreach ($rules as $type => $pattern) {
            if (preg_match($pattern, $ascii)) {
                return $type;
            }
        }

        return 'other';
    }

    /** Minúsculas sem acentos, para as expressões acima. */
    private static function fold(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');

        return strtr($lower, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c',
            // Confusões do OCR nos acentos do cabeçalho do CC («CARTÄO»).
            'ä' => 'a', 'å' => 'a', 'ö' => 'o', 'ü' => 'u', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ]);
    }
}
