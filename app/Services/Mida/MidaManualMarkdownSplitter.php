<?php

namespace App\Services\Mida;

/**
 * LF-100457 — splits a user-manual article (markdown) into retrieval passages
 * along its own headings.
 *
 * The manual used to go through [[MidaDocumentChunker]], which is built for
 * the Real Vida PDFs: it only knows «ARTIGO / CAPÍTULO» and ALL-CAPS labels as
 * headings, so a markdown article was cut into blind 1400-character windows,
 * often mid-word, each mixing several sections. A short question then had to
 * match a window where its answer was a few lines among unrelated ones (on DEV
 * «Como funciona a lista Por Prioridade?» scored 0.45, under the 0.5 bar).
 *
 * Here each `#`…`######` section is a passage with its heading path
 * («Navegar no painel › Por Prioridade»). A section longer than the ceiling is
 * packed paragraph by paragraph, never cut inside a word. Headings inside
 * fenced code blocks (``` or ~~~) are text, not headings.
 *
 * Every passage is a VERBATIM slice of the body (no re-joining, no line-ending
 * changes): the ticket flow only passes a long article's passage to the model
 * when MidaTicketSuggestionService::locatePassage() finds it in the body.
 */
class MidaManualMarkdownSplitter
{
    /** Same ceiling as the PDF chunker, so token budgets stay comparable. */
    public const MAX_CHARS = 1400;

    /** Passages shorter than this carry no answer on their own (same floor as the PDF chunker). */
    public const MIN_CHARS = 40;

    public const MAX_HEADING_CHARS = 255;

    /**
     * @return list<array{heading: ?string, content: string}>
     */
    public function split(string $markdown): array
    {
        $sections = [];       // [heading path, byte start, byte end] of each section body
        $stack = [];          // level => heading text
        $fence = null;
        $bodyStart = 0;
        $offset = 0;

        $close = function (int $end) use (&$sections, &$stack, &$bodyStart) {
            // manual_article_chunks.heading is a string(255): a longer path would fail the
            // insert, and reindexArticle() swallows that, dropping the whole article.
            $sections[] = [$stack === [] ? null : mb_substr(implode(' › ', $stack), 0, self::MAX_HEADING_CHARS), $bodyStart, $end];
        };

        foreach (explode("\n", $markdown) as $line) {
            $lineEnd = $offset + strlen($line) + 1;   // past the "\n"

            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $m)) {
                $marker = $m[1][0];
                if ($fence === null) {
                    $fence = $marker;
                } elseif ($fence === $marker) {
                    $fence = null;
                }
            } elseif ($fence === null && preg_match('/^\s{0,3}(#{1,6})\s+(.+?)[\s#]*$/u', $line, $m)) {
                $close($offset);
                $level = strlen($m[1]);
                $text = trim(preg_replace('/[*_`]+/u', '', $m[2]));
                foreach (array_keys($stack) as $l) {
                    if ($l >= $level) {
                        unset($stack[$l]);
                    }
                }
                if ($text !== '') {
                    $stack[$level] = $text;
                }
                ksort($stack);
                $bodyStart = min($lineEnd, strlen($markdown));
            }

            $offset = $lineEnd;
        }
        $close(strlen($markdown));

        $passages = [];
        foreach ($sections as [$heading, $from, $to]) {
            foreach ($this->pack($markdown, $from, $to) as $piece) {
                if (mb_strlen($piece) >= self::MIN_CHARS) {
                    $passages[] = ['heading' => $heading, 'content' => $piece];
                }
            }
        }

        return $passages;
    }

    /**
     * Greedy packing of whole paragraphs up to MAX_CHARS, as slices of $text.
     * A paragraph over the ceiling falls back to lines, a line to words, and an
     * unbroken run (a long URL) to a hard cut on a character boundary.
     *
     * @return list<string>
     */
    private function pack(string $text, int $from, int $to): array
    {
        $atoms = [];
        foreach ($this->spans($text, $from, $to, '/\n[ \t\r]*\n/') as [$a, $b]) {
            foreach ($this->fit($text, $a, $b, 0) as $atom) {
                $atoms[] = $atom;
            }
        }

        $out = [];
        $start = null;
        $end = null;
        foreach ($atoms as [$a, $b]) {
            if ($start !== null && mb_strlen(substr($text, $start, $b - $start)) <= self::MAX_CHARS) {
                $end = $b;

                continue;
            }
            if ($start !== null) {
                $out[] = substr($text, $start, $end - $start);
            }
            [$start, $end] = [$a, $b];
        }
        if ($start !== null) {
            $out[] = substr($text, $start, $end - $start);
        }

        return $out;
    }

    /** @return list<array{int, int}> byte spans in [$from, $to), split on $pattern, each trimmed of whitespace. */
    private function spans(string $text, int $from, int $to, string $pattern): array
    {
        $chunk = substr($text, $from, $to - $from);
        $spans = [];
        foreach (preg_split($pattern, $chunk, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$piece, $at]) {
            $left = strlen($piece) - strlen(ltrim($piece));
            $core = trim($piece);
            if ($core !== '') {
                $spans[] = [$from + $at + $left, $from + $at + $left + strlen($core)];
            }
        }

        return $spans;
    }

    /** @return list<array{int, int}> spans of at most MAX_CHARS characters. */
    private function fit(string $text, int $a, int $b, int $depth): array
    {
        if (mb_strlen(substr($text, $a, $b - $a)) <= self::MAX_CHARS) {
            return [[$a, $b]];
        }
        if ($depth >= 2) {
            // One unbroken run longer than the ceiling: cut on character boundaries.
            $out = [];
            while ($a < $b) {
                $piece = mb_strcut($text, $a, min($b - $a, self::MAX_CHARS));
                $len = max(1, strlen($piece));
                $out[] = [$a, $a + $len];
                $a += $len;
            }

            return $out;
        }
        $out = [];
        foreach ($this->spans($text, $a, $b, $depth === 0 ? '/\n/' : '/[ \t]+/') as [$x, $y]) {
            foreach ($this->fit($text, $x, $y, $depth + 1) as $span) {
                $out[] = $span;
            }
        }

        return $out;
    }
}
