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
     * «CARTÃO DE CIDADÃO» (com ou sem acentos, também o «CITIZEN CARD» do
     * verso), ou uma linha da zona de leitura ótica (MRZ) de um documento
     * português: `I<PRT…` ou três linhas de 30 caracteres [A-Z0-9<] com `<<`.
     */
    public static function looksLikeCitizenCard(string $text): bool
    {
        $ascii = self::fold($text);
        if (preg_match('/cartao\s*de\s*cidadao|citizen\s*card|carte\s*de\s*citoyen/u', $ascii)) {
            return true;
        }
        $compact = preg_replace('/[ \t]+/', '', strtoupper($text)) ?? '';
        if (preg_match('/I[<«]PRT/u', $compact)) {
            return true;
        }

        return preg_match_all('/^[A-Z0-9<]{28,32}$/m', $compact) >= 2 && str_contains($compact, '<<');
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
        ]);
    }
}
