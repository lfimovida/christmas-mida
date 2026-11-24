<?php

namespace App\Services\Mida;

/**
 * LF-101157 — records the model wrote with nothing behind them.
 *
 * DEV 24/11 (conversation 5257): «Que propostas de seguro estão em curso?» was
 * answered with a table of 8 proposals (2026/0001…, Ana Silva, 05/11/2026…) from
 * ONE model call: no tool ran, every row was invented. The prompt rules alone do
 * not stop that, so the server checks it: on a turn where no business tool ran,
 * an answer whose rows (table rows or list items) carry identifying values —
 * dates, references, numbers of 4+ digits — that appear nowhere in what the
 * model was given (system prompt, page, history, the question) is ungrounded.
 *
 * Values copied from the conversation pass (a follow-up that re-orders an
 * earlier list), and so do how-to steps without record values, law citations
 * and answers with fewer than {@see self::MIN_ROWS} such rows.
 */
final class MidaUngroundedRecords
{
    public const MIN_ROWS = 2;

    /** One more round: the model is told, the invented rows are not sent back to it. */
    public const NUDGE = 'A resposta que ia dar apresentava registos (datas, números, referências) que não vieram de nenhuma ferramenta nem desta conversa: '
        .'não foram consultados e não podem ser mostrados. Chame agora a ferramenta de consulta adequada para obter os registos reais; '
        .'se nenhuma ferramenta servir, diga ao utilizador que não consegue confirmar esses dados e indique o ecrã onde os pode ver. Nunca invente registos.';

    /** The server's answer when the model still lists records it never consulted. */
    public const HONEST = 'Não consegui confirmar esses registos na plataforma, por isso não lhe mostro uma lista que não verifiquei. Tente de novo ou consulte o ecrã respetivo.';

    private const DATE = '/\b(?:(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})|(\d{4})-(\d{1,2})-(\d{1,2}))\b/u';

    /** «2026/0001», «LFS11023», «213 456 789» (digit groups joined by single spaces). */
    private const REFERENCE = '/[\p{L}]*\d(?:[\p{L}\d\/.\-]|\s(?=\d))*\d/u';

    /** A citation of a law or regulation is not a platform record. */
    private const CITATION = '/(?:\blei|\bdecreto|\bdl|\bportaria|\bregulamento|\bdiretiva|\bdirectiva|\bartigo|\bart\.|\bn\.?\s?º)[^|\n]{0,20}$/iu';

    /**
     * @param  array<int, array{role?: string, content?: mixed}>  $context  the messages the model was given
     */
    public static function ungrounded(string $answer, array $context): bool
    {
        return self::inventedRows($answer, $context) >= self::MIN_ROWS;
    }

    /**
     * @param  array<int, array{role?: string, content?: mixed}>  $context
     */
    public static function inventedRows(string $answer, array $context): int
    {
        $rows = self::rows($answer);
        if (count($rows) < self::MIN_ROWS) {
            return 0;
        }
        $text = '';
        foreach ($context as $message) {
            if (is_string($message['content'] ?? null)) {
                $text .= "\n".$message['content'];
            }
        }
        $dates = array_fill_keys(self::dates($text), true);
        $alnum = self::alnum($text);

        $invented = 0;
        foreach ($rows as $row) {
            foreach (self::dates($row) as $date) {
                if (! isset($dates[$date])) {
                    $invented++;

                    continue 2;
                }
            }
            foreach (self::references(preg_replace(self::DATE, ' ', $row) ?? $row) as $reference) {
                if (! str_contains($alnum, $reference)) {
                    $invented++;

                    continue 2;
                }
            }
        }

        return $invented;
    }

    /** Table data rows and list items. @return list<string> */
    private static function rows(string $answer): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $answer) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '|')) {
                if (preg_match('/^[|\s:\-]+$/u', $line)) {
                    continue;   // the separator line
                }
                $rows[] = $line;
            } elseif (preg_match('/^(?:[-*•]|\d{1,2}[.)])\s+\S/u', $line)) {
                $rows[] = $line;
            }
        }

        return $rows;
    }

    /** @return list<string> Y-m-d */
    private static function dates(string $text): array
    {
        preg_match_all(self::DATE, $text, $matches, PREG_SET_ORDER);
        $dates = [];
        foreach ($matches as $m) {
            [$y, $mo, $d] = ($m[1] ?? '') !== '' ? [$m[3], $m[2], $m[1]] : [$m[4], $m[5], $m[6]];
            $dates[] = sprintf('%04d-%02d-%02d', (int) $y, (int) $mo, (int) $d);
        }

        return $dates;
    }

    /** References with 4+ digits, separators dropped, citations skipped. @return list<string> */
    private static function references(string $row): array
    {
        preg_match_all(self::REFERENCE, $row, $matches, PREG_OFFSET_CAPTURE);
        $references = [];
        foreach ($matches[0] as [$token, $offset]) {
            if (preg_match_all('/\d/', $token) < 4) {
                continue;
            }
            if (preg_match(self::CITATION, substr($row, 0, $offset))) {
                continue;
            }
            $references[] = self::alnum($token);
        }

        return $references;
    }

    private static function alnum(string $text): string
    {
        return preg_replace('/[^\p{L}\d]+/u', '', mb_strtolower($text)) ?? '';
    }
}
