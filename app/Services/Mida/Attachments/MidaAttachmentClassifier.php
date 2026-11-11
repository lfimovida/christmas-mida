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

    /**
     * Rótulos bilingues que só o Cartão de Cidadão (frente/verso) junta. Dois
     * ou mais = CC, mesmo com o cabeçalho ilegível. Expressões sobre o texto
     * dobrado (fold), tolerantes ao OCR (espaços, «n.º», «no», «n°»).
     */
    private const CC_LABELS = [
        '/apelido\s*\(?s\)?/u',
        '/\bsurnames?\b/u',
        '/given\s*names?/u',
        '/n\W{0,3}[o0º°]?\W{0,3}\s*(do\s*)?documento|document\s*n[o0º°]/u',
        '/data\s*de\s*validade|date\s*of\s*expiry/u',
        '/\bnationality\b/u',
        '/date\s*of\s*birth/u',
        '/\bsexo\s*\/\s*sex\b|\bsex\b/u',
        '/\baltura\b|\bheight\b/u',
        '/filiac[a-z]{1,3}|\bparents\b/u',
        '/civil\s*id|identificac[a-z]{1,3}\s*civil/u',
        '/n\W{0,3}[o0º°]?\W{0,3}\s*utente|n\W{0,3}[o0º°]?\W{0,3}\s*seguranca\s*social|social\s*security\s*n/u',
        '/tax\s*n[o0º°]|n\W{0,3}[o0º°]?\W{0,3}\s*identificac[a-z]{1,3}\s*fiscal/u',
    ];

    /**
     * Parece um Cartão de Cidadão (decisão D5 b; na dúvida, sim):
     *  - «CARTÃO DE CIDADÃO» mesmo mal lido pelo OCR («CARTÄO», «CARTAD DE
     *    CIDADAO»), ou o «CITIZEN CARD» do verso;
     *  - dois ou mais rótulos bilingues do cartão (CC_LABELS);
     *  - a zona de leitura ótica (MRZ) com as confusões do OCR: `I<PRT`,
     *    `IDPRT`, `IKPRT`, corridas de `<` (ou `<`/`K` misturados) e linhas TD1
     *    de ~30 caracteres [A-Z0-9<].
     */
    public static function looksLikeCitizenCard(string $text): bool
    {
        $ascii = self::fold($text);
        if (preg_match('/cart\S{1,3}\s*d[eo]\s*cidad\S{1,3}|citizen\s*card|carte\s*de\s*citoyen/u', $ascii)) {
            return true;
        }
        $labels = 0;
        foreach (self::CC_LABELS as $label) {
            $labels += preg_match($label, $ascii) ? 1 : 0;
        }
        if ($labels >= 2) {
            return true;
        }

        $compact = preg_replace('/[ \t]+/', '', strtoupper($text)) ?? '';
        if (preg_match('/I[<«KDC]?[<«K]?PRT/u', $compact) && preg_match('/[<«K]{4,}/u', $compact)) {
            return true;
        }
        if (preg_match('/[<«]{3,}|(?:<K|K<)[<K]{2,}/u', $compact)) {
            return true;
        }

        return preg_match_all('/^[A-Z0-9<«]{28,32}$/mu', $compact) >= 2
            && preg_match('/[<«K]{3,}$/mu', $compact);
    }

    public static function detect(string $text): string
    {
        if (self::looksLikeCitizenCard($text)) {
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
