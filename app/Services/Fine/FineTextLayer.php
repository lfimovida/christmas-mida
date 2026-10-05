<?php

namespace App\Services\Fine;

/**
 * LF-100447 — o texto que o pdftotext tirou de uma FINE serve para a extração?
 *
 * Um PDF impresso do portal do banco pelo PDFCreator/Ghostscript tem só fontes
 * Type 3 sem mapa ToUnicode: as páginas leem-se bem, mas o pdftotext devolve
 * letras trocadas («HIHI jccklmcmm tpIu»). O texto não está vazio, por isso a
 * guarda de «sem OCR» não disparava e o modelo recebia lixo.
 *
 * O texto não serve quando:
 *  - não tem nenhuma palavra (vazio, só form feeds de um PDF digitalizado, só
 *    números);
 *  - tem 3+ páginas e quase nada escrito em cada uma (digitalizado, com o
 *    rodapé ou um carimbo como único texto);
 *  - tem palavras suficientes para se julgar a LÍNGUA e não é língua: num texto
 *    português a sério, palavras curtas e frequentes («de», «do», «que»,
 *    «para»…) são perto de um terço das palavras (0,29–0,34 nas 75 FINEs
 *    reais do dev a 01/10); numa cifra de letras quase nenhuma sobrevive (no
 *    máximo 0,11 em 2000 cifras aleatórias de um texto de FINE). Uma FINE
 *    legível com pouca prosa passa também se trouxer várias palavras próprias
 *    de uma FINE (TAEG, Euribor, mutuante…; 12–14 nas FINEs reais).
 *
 * Um texto curto demais para se julgar segue pelo texto, como antes.
 */
final class FineTextLayer
{
    /** Palavras (2+ letras) a partir das quais se julga a língua. */
    private const MIN_WORDS_TO_JUDGE = 40;

    /** Fração mínima de palavras comuns entre as palavras com 2+ letras. */
    private const MIN_COMMON_SHARE = 0.2;

    /** Palavras de FINE distintas que, sozinhas, provam que o texto se lê. */
    private const MIN_ANCHORS = 3;

    /** Páginas a partir das quais se mede a densidade, e o mínimo por página. */
    private const MIN_PAGES_FOR_DENSITY = 3;

    private const MIN_WORDS_PER_PAGE = 20;

    /**
     * Palavras curtas e muito frequentes em português (e algumas em inglês,
     * para uma FINE/ESIS em inglês não ir para a imagem sem precisar).
     */
    private const COMMON_WORDS = [
        'de', 'da', 'do', 'das', 'dos', 'em', 'no', 'na', 'nos', 'nas', 'um', 'uma',
        'com', 'por', 'para', 'pelo', 'pela', 'que', 'se', 'ao', 'aos', 'ou', 'os',
        'as', 'não', 'nao', 'mais', 'ser', 'sua', 'seu', 'este', 'esta', 'deve',
        'pode', 'caso', 'sobre', 'entre', 'como', 'até', 'após', 'sem', 'são',
        'the', 'of', 'and', 'to', 'in', 'for', 'is', 'on', 'be', 'this', 'with',
    ];

    /** Palavras próprias de uma FINE (em minúsculas). */
    private const ANCHORS = [
        'taeg', 'tan', 'euribor', 'mutuante', 'montante', 'prestação', 'prestacao',
        'spread', 'empréstimo', 'emprestimo', 'crédito', 'credito', 'indexante',
        'reembolso', 'mutuário', 'mutuario', 'fine',
    ];

    /**
     * @return array{usable: bool, reason: string, pages: int, words: int, common_share: float, anchors: int}
     *   Só contagens: o texto da FINE (dados de cliente) nunca sai daqui.
     */
    public static function assess(string $text): array
    {
        // O pdftotext termina cada página com um form feed.
        $pages = max(1, substr_count($text, "\x0C"));

        preg_match_all('/\p{L}{2,}/u', mb_strtolower($text), $m);
        $words = $m[0];
        $total = count($words);

        $common = 0;
        $anchors = [];
        $commonSet = array_flip(self::COMMON_WORDS);
        $anchorSet = array_flip(self::ANCHORS);
        foreach ($words as $word) {
            if (isset($commonSet[$word])) {
                $common++;
            }
            if (isset($anchorSet[$word])) {
                $anchors[$word] = true;
            }
        }
        $share = $total > 0 ? $common / $total : 0.0;

        $reason = match (true) {
            $total === 0 => 'no_words',
            $pages >= self::MIN_PAGES_FOR_DENSITY && $total < $pages * self::MIN_WORDS_PER_PAGE => 'sparse_pages',
            $total >= self::MIN_WORDS_TO_JUDGE && $share < self::MIN_COMMON_SHARE && count($anchors) < self::MIN_ANCHORS => 'not_language',
            default => 'ok',
        };

        return [
            'usable' => $reason === 'ok',
            'reason' => $reason,
            'pages' => $pages,
            'words' => $total,
            'common_share' => round($share, 3),
            'anchors' => count($anchors),
        ];
    }
}
