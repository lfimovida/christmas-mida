<?php

namespace App\Services\Mida;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Turns an RVS product PDF into clean, citeable text chunks.
 *
 * Strategy:
 *  1. Extract text with `pdftotext -layout`, page-separated by form feeds.
 *  2. Drop running headers/footers via frequency analysis (any line repeated
 *     across most pages) plus a few known boilerplate patterns.
 *  3. Split on natural headings — ARTIGO / CAPÍTULO for Condições Gerais, and
 *     the labelled uppercase sections for IPCs — so each chunk is a coherent
 *     clause. Oversized blocks are windowed with overlap, keeping the heading.
 */
class MidaDocumentChunker
{
    /** Soft target / hard ceiling for chunk size, in characters (~ a few hundred tokens). */
    private const MAX_CHARS = 1400;

    private const OVERLAP_CHARS = 200;

    /** Lines matching these are always boilerplate, regardless of frequency. */
    private const BOILERPLATE = [
        '/^Real Vida Seguros, S\.?A\.?$/iu',
        '/^Registada na Conservat/iu',
        '/^Pessoa Cole[ct]tiva/iu',
        '/^Capital Social/iu',
        '/^Mod\.?\s*RV/iu',
        '/^P[áa]gina\s+\d+/iu',
        '/^\d{1,3}$/',                       // bare page numbers
        '/^www\.realvidaseguros\.pt/iu',
    ];

    /** @return array{text: string, page_count: int} */
    public function extract(string $pdfPath): array
    {
        if (! file_exists($pdfPath)) {
            throw new RuntimeException("Ficheiro não encontrado: {$pdfPath}");
        }

        // -bbox-layout gives every word's x/y bounding box. The CG documents are
        // two-column with a ragged gutter (column 1 overflows toward column 2),
        // which defeats both pdftotext's reading-order mode and character-column
        // splitting. Assigning each word to a column by its LEFT edge separates
        // them cleanly, so we rebuild true reading order: whole left column, then
        // whole right column, per page.
        $result = Process::timeout(120)->run(['pdftotext', '-bbox-layout', '-enc', 'UTF-8', $pdfPath, '-']);
        if (! $result->successful()) {
            throw new RuntimeException("pdftotext falhou para {$pdfPath}: " . $result->errorOutput());
        }

        $rawPages = $this->parsePages($result->output());
        $pageCount = count($rawPages);

        $pages = array_map(fn ($page) => $this->layoutPage($page['words'], $page['width']), $rawPages);

        $clean = $this->stripBoilerplate($pages);

        return ['text' => $clean, 'page_count' => max(1, $pageCount)];
    }

    /**
     * Parse the -bbox-layout XHTML into pages of words with coordinates.
     *
     * @return list<array{width: float, words: list<array{t: string, x0: float, x1: float, y0: float, y1: float}>}>
     */
    private function parsePages(string $xml): array
    {
        $pages = [];
        if (! preg_match_all('/<page width="([\d.]+)" height="[\d.]+">(.*?)<\/page>/s', $xml, $pageMatches, PREG_SET_ORDER)) {
            return $pages;
        }

        foreach ($pageMatches as $pm) {
            $width = (float) $pm[1];
            $words = [];
            if (preg_match_all('/<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(.*?)<\/word>/s', $pm[2], $wm, PREG_SET_ORDER)) {
                foreach ($wm as $w) {
                    $text = html_entity_decode($w[5], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (trim($text) === '') {
                        continue;
                    }
                    $words[] = [
                        't' => $text,
                        'x0' => (float) $w[1],
                        'y0' => (float) $w[2],
                        'x1' => (float) $w[3],
                        'y1' => (float) $w[4],
                    ];
                }
            }
            $pages[] = ['width' => $width, 'words' => $words];
        }

        return $pages;
    }

    /**
     * Rebuild a page's reading order from its words. Two-column pages emit the
     * full left column then the full right column; single-column pages emit
     * top-to-bottom. Words are grouped into lines by their y-coordinate.
     */
    private function layoutPage(array $words, float $width): string
    {
        if ($words === []) {
            return '';
        }

        $split = $this->detectColumnSplit($words, $width);

        if ($split === null) {
            return $this->wordsToText($words);
        }

        $left = array_filter($words, fn ($w) => ($w['x0'] + $w['x1']) / 2 < $split);
        $right = array_filter($words, fn ($w) => ($w['x0'] + $w['x1']) / 2 >= $split);

        $leftText = $this->wordsToText(array_values($left));
        $rightText = $this->wordsToText(array_values($right));

        return trim($leftText . "\n" . $rightText);
    }

    /**
     * Decide whether a page is two-column and where the split is. Looks for a
     * strong secondary cluster of word LEFT edges near the page's middle (the
     * second column's left margin). Returns the split x, or null if single-column.
     */
    private function detectColumnSplit(array $words, float $width): ?float
    {
        if (count($words) < 30 || $width <= 0) {
            return null;
        }

        // Histogram of word left edges (10pt bins).
        $bin = 10;
        $hist = [];
        foreach ($words as $w) {
            $b = (int) floor($w['x0'] / $bin);
            $hist[$b] = ($hist[$b] ?? 0) + 1;
        }

        $leftPeak = 0;                               // dominant left margin (col 1)
        foreach ($hist as $b => $count) {
            if ($b * $bin < $width * 0.30) {
                $leftPeak = max($leftPeak, $count);
            }
        }

        // Strongest left-edge cluster in the central band = column 2's margin.
        $centralPeak = 0;
        $centralBin = null;
        foreach ($hist as $b => $count) {
            $x = $b * $bin;
            if ($x >= $width * 0.40 && $x <= $width * 0.62 && $count > $centralPeak) {
                $centralPeak = $count;
                $centralBin = $b;
            }
        }

        if ($centralBin === null || $leftPeak === 0) {
            return null;
        }

        // A real second column begins on many lines; spread-out mid-line word
        // starts (single column) never concentrate like this.
        if ($centralPeak < max(5, 0.35 * $leftPeak)) {
            return null;
        }

        // Split just left of column 2's margin so its words land on the right.
        return $centralBin * $bin - 6;
    }

    /** Group words into lines by y, sort, and join into text. */
    private function wordsToText(array $words): string
    {
        if ($words === []) {
            return '';
        }

        usort($words, fn ($a, $b) => $a['y0'] <=> $b['y0']);

        $lines = [];
        $current = [];
        $lineY = null;
        foreach ($words as $w) {
            $h = max(4.0, $w['y1'] - $w['y0']);
            if ($lineY === null || abs($w['y0'] - $lineY) <= $h * 0.6) {
                $current[] = $w;
                $lineY = $lineY ?? $w['y0'];
            } else {
                $lines[] = $this->joinLine($current);
                $current = [$w];
                $lineY = $w['y0'];
            }
        }
        if ($current !== []) {
            $lines[] = $this->joinLine($current);
        }

        return implode("\n", $lines);
    }

    private function joinLine(array $words): string
    {
        usort($words, fn ($a, $b) => $a['x0'] <=> $b['x0']);

        return trim(preg_replace('/\s+/u', ' ', implode(' ', array_column($words, 't'))));
    }

    /**
     * Heading-aware chunking.
     *
     * @return list<array{heading: ?string, content: string}>
     */
    public function chunk(string $text): array
    {
        $lines = explode("\n", $text);
        $count = count($lines);

        $blocks = [];                 // list of [heading, body-lines]
        $currentHeading = null;
        $currentBody = [];

        $flush = function () use (&$blocks, &$currentHeading, &$currentBody) {
            $body = trim(implode("\n", $currentBody));
            if ($currentHeading !== null || $body !== '') {
                $blocks[] = ['heading' => $currentHeading, 'body' => $body];
            }
            $currentBody = [];
        };

        for ($i = 0; $i < $count; $i++) {
            $trimmed = trim($lines[$i]);
            if ($trimmed === '') {
                $currentBody[] = $lines[$i];
                continue;
            }

            if ($this->isHeading($trimmed)) {
                $flush();
                $heading = $this->cleanHeading($trimmed);

                // In the body, an article header is split across two lines:
                // "ARTIGO 7.º" then its title "PERÍODO DE CARÊNCIA". Fold the
                // following short all-caps title line into the heading.
                if (preg_match('/^(ARTIGO|CL[ÁA]USULA)\b[\s.\dºo]*$/iu', $heading)) {
                    $j = $i + 1;
                    while ($j < $count && trim($lines[$j]) === '') {
                        $j++;
                    }
                    if ($j < $count) {
                        $next = trim($lines[$j]);
                        if ($this->isUppercaseLabel($next) && ! preg_match('/^(ARTIGO|CAP[IÍ]TULO|CL[ÁA]USULA)\b/iu', $next)) {
                            $heading .= ' - ' . $this->cleanHeading($next);
                            $i = $j;
                        }
                    }
                }

                $currentHeading = $heading;
            } else {
                $currentBody[] = $lines[$i];
            }
        }
        $flush();

        // Expand blocks into size-bounded chunks, repeating the heading on each
        // window so every chunk stands alone when retrieved out of context.
        $chunks = [];
        foreach ($blocks as $block) {
            $heading = $block['heading'];
            $body = $this->normalizeWhitespace($block['body']);
            if ($heading === null && $body === '') {
                continue;
            }

            foreach ($this->windows($body) as $piece) {
                $chunks[] = ['heading' => $heading, 'content' => $piece];
            }
        }

        // Drop heading-only / near-empty chunks (índice entries, stray labels).
        // A passage is only useful for retrieval if it carries real text.
        return array_values(array_filter(
            $chunks,
            fn (array $c) => mb_strlen(trim($c['content'])) >= 40
        ));
    }

    public function estimateTokens(string $text): int
    {
        // Rough heuristic good enough for budgeting: ~4 chars per token.
        return (int) ceil(mb_strlen($text) / 4);
    }

    private function stripBoilerplate(array $pages): string
    {
        // Count normalized line frequency across pages.
        $freq = [];
        $perPageLines = [];
        foreach ($pages as $page) {
            $seenOnPage = [];
            $lines = [];
            foreach (explode("\n", $page) as $line) {
                $norm = $this->normalizeWhitespace($line);
                $lines[] = $line;
                if ($norm === '') {
                    continue;
                }
                $key = mb_strtolower($norm);
                if (! isset($seenOnPage[$key])) {
                    $seenOnPage[$key] = true;
                    $freq[$key] = ($freq[$key] ?? 0) + 1;
                }
            }
            $perPageLines[] = $lines;
        }

        $pageCount = max(1, count($pages));
        // A line on >40% of pages (and at least 3) is a running header/footer.
        $threshold = max(3, (int) ceil($pageCount * 0.4));

        $out = [];
        foreach ($perPageLines as $lines) {
            foreach ($lines as $line) {
                $norm = $this->normalizeWhitespace($line);
                if ($norm === '') {
                    $out[] = '';
                    continue;
                }
                if (($freq[mb_strtolower($norm)] ?? 0) >= $threshold) {
                    continue; // running header/footer
                }
                if ($this->isExplicitBoilerplate($norm)) {
                    continue;
                }
                $out[] = $line;
            }
        }

        // Collapse 3+ blank lines down to a single blank separator.
        $text = preg_replace("/\n{3,}/", "\n\n", implode("\n", $out));

        return trim($text);
    }

    private function isExplicitBoilerplate(string $line): bool
    {
        foreach (self::BOILERPLATE as $pattern) {
            if (preg_match($pattern, $line)) {
                return true;
            }
        }

        return false;
    }

    private function isHeading(string $line): bool
    {
        if ($line === '' || mb_strlen($line) > 120) {
            return false;
        }

        // Numbered clause / chapter / special-condition headings (Condições Gerais).
        if (preg_match('/^(ARTIGO|CAP[IÍ]TULO|CL[ÁA]USULA|CONDI[ÇC][ÃA]O ESPECIAL)\b/iu', $line)) {
            return true;
        }

        // Labelled uppercase section headers (IPCs): PRODUTO, DESCRIÇÃO,
        // COBERTURAS, EXCLUSÕES, ÂMBITO DO SEGURO, etc.
        return $this->isUppercaseLabel($line);
    }

    /**
     * A short, mostly-uppercase line with no terminal punctuation — the shape of
     * a section label or an article title. Excludes anything ending in a colon
     * (definition terms like "Médico:") or a period (sentences).
     */
    private function isUppercaseLabel(string $line): bool
    {
        // Strip trailing índice tabs + page number before measuring.
        $line = $this->cleanHeading($line);
        $len = mb_strlen($line);
        if ($len < 3 || $len > 70 || preg_match('/[.:;,]$/u', $line)) {
            return false;
        }

        $letters = preg_replace('/[^\p{L}]/u', '', $line);
        if ($letters === '' || mb_strlen($letters) < 3) {
            return false;
        }

        $upper = preg_replace('/[^\p{Lu}]/u', '', $line);

        return mb_strlen($upper) / mb_strlen($letters) >= 0.85;
    }

    /** Strip trailing índice tabs + page numbers and collapse internal whitespace. */
    private function cleanHeading(string $line): string
    {
        $line = preg_replace('/[\t ]*\d+\s*$/u', '', $line);  // trailing page number
        $line = preg_replace('/\s+/u', ' ', $line);

        return trim($line);
    }

    /** Split an oversized body into overlapping windows on paragraph/sentence breaks. */
    private function windows(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }
        if (mb_strlen($body) <= self::MAX_CHARS) {
            return [$body];
        }

        $windows = [];
        $start = 0;
        $length = mb_strlen($body);

        while ($start < $length) {
            // Final window: emit the remainder and stop. This also avoids the
            // degenerate case where a short tail (< overlap) would otherwise
            // advance one char at a time and spawn hundreds of dupes.
            if ($start + self::MAX_CHARS >= $length) {
                $tail = trim(mb_substr($body, $start));
                if ($tail !== '') {
                    $windows[] = $tail;
                }
                break;
            }

            $slice = mb_substr($body, $start, self::MAX_CHARS);
            // Prefer to break on a paragraph, then sentence, then line/clause.
            $break = $this->lastBreakPos($slice);
            if ($break !== null && $break > self::MAX_CHARS * 0.5) {
                $slice = mb_substr($slice, 0, $break);
            }

            $trimmed = trim($slice);
            if ($trimmed !== '') {
                $windows[] = $trimmed;
            }

            // Always make forward progress beyond the overlap window.
            $sliceLen = mb_strlen($slice);
            $start += max($sliceLen - self::OVERLAP_CHARS, (int) (self::MAX_CHARS / 2));
        }

        return $windows;
    }

    private function lastBreakPos(string $slice): ?int
    {
        foreach (["\n\n", '. ', "\n", '; '] as $sep) {
            $pos = mb_strrpos($slice, $sep);
            if ($pos !== false) {
                return $pos + mb_strlen($sep);
            }
        }

        return null;
    }

    private function normalizeWhitespace(string $line): string
    {
        // -layout pads with runs of spaces; collapse them but keep the line.
        return trim(preg_replace('/[ \t]+/u', ' ', $line));
    }
}
