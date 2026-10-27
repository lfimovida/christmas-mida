<?php

namespace App\Services\Fine;

/**
 * LF-1524 — o texto de uma FINE longa em partes que cabem num pedido ao modelo.
 *
 * Uma FINE real tem 18–29 páginas e vai num só pedido, como sempre. Um PDF de
 * 87 páginas (uma FINE com anexos, ou várias FINEs juntas) passava os 200 000
 * caracteres de FINE_MAX_CHARS e o resto era cortado sem aviso (processo 5054,
 * 26/10). Aqui o texto parte-se pelas páginas (o pdftotext termina cada uma com
 * um form feed) em partes de no máximo FINE_CHUNK_MAX_CHARS, de preferência a
 * começar no início de uma FINE, para cada FINE ir inteira num pedido.
 *
 * Só contagens e números de página saem daqui para o log; o texto não.
 */
final class FineTextChunker
{
    /** Linhas de quadro a partir das quais uma página pode ser só plano financeiro. */
    private const MIN_TABLE_ROWS = 20;

    /** Fração mínima das linhas da página que são linhas do quadro. */
    private const MIN_TABLE_SHARE = 0.9;

    /**
     * Uma linha fora do quadro com qualquer destas palavras faz a página ficar:
     * pode ser uma oferta (taxa, spread, montante, MTIC, comissões, imposto do
     * selo, prestação…), nunca se arrisca. Um cabeçalho de quadro com
     * «Prestação» faz a página ficar: na dúvida a página vai (revisão #762).
     */
    private const OFFER_WORDS = '/\b(?:tan|taeg|mtic|spread|indexante|oferta|ofertas|mutuante|montante|euribor|cen[áa]rio)\b|taxa\s+(?:fixa|vari|mista|de\s+juro|nominal)|comiss(?:[ãa]o|[õo]es)|imposto\s+d[eo]\s+selo|presta[çc](?:[ãa]o|[õo]es)|%/iu';

    /**
     * As páginas do texto do pdftotext, pela ordem, sem o form feed final.
     *
     * @return list<string>
     */
    public static function pages(string $text): array
    {
        $pages = explode("\x0C", $text);
        if (count($pages) > 1 && trim((string) end($pages)) === '') {
            array_pop($pages);
        }

        return $pages;
    }

    /**
     * A página é SÓ um quadro de amortização (plano financeiro): pelo menos 20
     * linhas e 90% das linhas são só números, datas e montantes (3+ valores com
     * cêntimos, sem uma letra), e nenhuma das outras linhas fala de taxa,
     * spread, montante, oferta ou percentagem. O prompt já manda ignorar as
     * projeções; estas páginas são o grosso de uma FINE longa (~3,5k
     * caracteres cada) e não têm dados de oferta. Na dúvida a página fica.
     */
    public static function isRepaymentTablePage(string $page): bool
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $page)), fn (string $l) => $l !== ''));
        if (count($lines) < self::MIN_TABLE_ROWS) {
            return false;
        }

        $rows = 0;
        $other = [];
        foreach ($lines as $line) {
            if (preg_match('/^[\d\s.,\/\-€|*]+$/u', $line) && preg_match_all('/\d,\d{2}(?!\d)/u', $line) >= 3) {
                $rows++;
            } else {
                $other[] = $line;
            }
        }
        if ($rows < self::MIN_TABLE_ROWS || $rows < self::MIN_TABLE_SHARE * count($lines)) {
            return false;
        }
        foreach ($other as $line) {
            if (preg_match(self::OFFER_WORDS, $line)) {
                return false;
            }
        }

        return true;
    }

    /** A página abre uma FINE (o título normalizado e a secção do mutuante). */
    public static function startsFine(string $page): bool
    {
        return (bool) preg_match('/Ficha\s+de\s+Informa[çc][ãa]o\s+Normalizada/iu', $page)
            && (bool) preg_match('/Mutuante/iu', $page);
    }

    /**
     * As partes, cada uma com no máximo $maxChars caracteres. As chaves de
     * $pages são os índices (base 0) das páginas no PDF; uma página omitida
     * (plano financeiro) simplesmente não está lá. Uma parte nunca corta uma
     * página, a não ser que a página sozinha passe $maxChars (aí parte-se por
     * linhas). Quando uma parte enche, e há dentro dela o início de outra FINE
     * na segunda metade, a parte acaba antes desse início.
     *
     * @param  array<int, string>  $pages
     * @return list<array{from: int, to: int, pages: list<int>, text: string}>  from/to: páginas 1..N
     */
    public static function chunks(array $pages, int $maxChars): array
    {
        $maxChars = max(1000, $maxChars);
        $chunks = [];
        /** @var array<int, string> $current */
        $current = [];

        $length = static fn (array $set): int => array_sum(array_map(fn (string $p) => mb_strlen($p) + 1, $set));
        $flush = static function (array $set) use (&$chunks): void {
            if ($set === []) {
                return;
            }
            $indexes = array_keys($set);
            $chunks[] = [
                'from' => $indexes[0] + 1,
                'to' => end($indexes) + 1,
                'pages' => array_map(fn (int $i) => $i + 1, $indexes),
                'text' => implode("\x0C", $set) . "\x0C",
            ];
        };

        foreach ($pages as $index => $page) {
            $size = mb_strlen($page) + 1;

            if ($size > $maxChars) {
                $flush($current);
                $current = [];
                foreach (self::splitLongPage($page, $maxChars) as $piece) {
                    $chunks[] = ['from' => $index + 1, 'to' => $index + 1, 'pages' => [$index + 1], 'text' => $piece];
                }

                continue;
            }

            if ($current !== [] && $length($current) + $size > $maxChars) {
                // A última FINE que começa nesta parte (não na 1.ª página dela) e
                // deixa pelo menos meia parte para trás passa para a parte seguinte.
                $keys = array_keys($current);
                $cut = null;
                for ($k = count($keys) - 1; $k > 0; $k--) {
                    if (self::startsFine($current[$keys[$k]])) {
                        $cut = $k;
                        break;
                    }
                }
                if ($cut !== null && $length(array_slice($current, 0, $cut, true)) >= $maxChars / 2) {
                    $tail = array_slice($current, $cut, null, true);
                    $flush(array_slice($current, 0, $cut, true));
                    $current = $tail;
                    if ($length($current) + $size > $maxChars) {
                        $flush($current);
                        $current = [];
                    }
                } else {
                    $flush($current);
                    $current = [];
                }
            }

            $current[$index] = $page;
        }
        $flush($current);

        return $chunks;
    }

    /** @return list<string> pedaços de uma página enorme, cortados no fim de uma linha. */
    private static function splitLongPage(string $page, int $maxChars): array
    {
        $pieces = [];
        $buffer = '';
        foreach (preg_split('/(?<=\n)/', $page) ?: [] as $line) {
            while (mb_strlen($line) > $maxChars) {
                if ($buffer !== '') {
                    $pieces[] = $buffer;
                    $buffer = '';
                }
                $pieces[] = mb_substr($line, 0, $maxChars);
                $line = mb_substr($line, $maxChars);
            }
            if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($line) > $maxChars) {
                $pieces[] = $buffer;
                $buffer = '';
            }
            $buffer .= $line;
        }
        if ($buffer !== '') {
            $pieces[] = $buffer;
        }

        return $pieces;
    }
}
