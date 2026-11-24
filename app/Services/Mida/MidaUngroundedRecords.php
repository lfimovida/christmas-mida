<?php

namespace App\Services\Mida;

/**
 * LF-101157 — records the model wrote with nothing behind them.
 *
 * DEV 24/11 (conversation 5257): «Que propostas de seguro estão em curso?» was
 * answered with a table of 8 proposals (2026/0001…, Ana Silva, 05/11/2026…) from
 * ONE model call: no tool ran, every row was invented. The prompt rules alone do
 * not stop that, so the server checks it (LF-101161: on every turn, against what
 * the model was given including data-tool results, never page/memory tool results):
 * an answer whose rows (table rows or list items) carry identifying values —
 * record references (proposal, process, policy numbers: 4+ digits) — that appear nowhere in what the
 * model was given (system prompt, page, history, the question) is ungrounded.
 * Dates, amounts and phone numbers alone never are (t43 on #1686): only record references.
 *
 * Values copied from the conversation pass (a follow-up that re-orders an
 * earlier list), and so do how-to steps without record values, law citations
 * and answers with fewer than {@see self::MIN_ROWS} such rows.
 *
 * Counts too (same conversation, the turn before): «Quantas leads novas
 * entraram esta semana?» → «Desde segunda-feira, entraram 23 leads novas» from
 * one call, no tool; DEV had 0. A count of platform records stated with an
 * existence verb («tem/há/entraram/encontrei N leads») that is nowhere in the
 * context is ungrounded on its own.
 */
final class MidaUngroundedRecords
{
    public const MIN_ROWS = 2;

    /**
     * LF-101161 — tools whose results are not platform data: opening a page or a form, the
     * browser, the memory. Their results never ground a row or a count («abre as leads» +
     * «entraram 23 leads» is still checked).
     */
    public const NON_DATA_TOOLS = ['navigate_platform', 'open_page', 'remember', 'forget',
        Browser\MidaBrowser::TOOL, Browser\MidaBrowser::SITE_TOOL];

    /** One more round: the model is told, the invented rows are not sent back to it. */
    public const NUDGE = 'A resposta que ia dar apresentava registos ou contagens (datas, números, referências, quantidades) que não vieram de nenhuma ferramenta nem desta conversa: '
        .'não foram consultados e não podem ser mostrados. Chame agora a ferramenta de consulta adequada para obter os registos ou a contagem reais; '
        .'se nenhuma ferramenta servir, diga ao utilizador que não consegue confirmar esses dados e indique o ecrã onde os pode ver. Nunca invente registos.';

    /** The server's answer when the model still lists records it never consulted. */
    public const HONEST = 'Não consegui confirmar esses dados na plataforma, por isso não lhe mostro registos nem números que não verifiquei. Tente de novo ou consulte o ecrã respetivo.';

    private const DATE = '/\b(?:(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})|(\d{4})-(\d{1,2})-(\d{1,2}))\b/u';

    /** «2026/0001», «LFS11023», «213 456 789» (digit groups joined by single spaces). */
    private const REFERENCE = '/[\p{L}]*\d(?:[\p{L}\d\/.\-]|\s(?=\d))*\d/u';

    /** A citation of a law or regulation is not a platform record. */
    private const CITATION = '/(?:\blei|\bdecreto|\bdl|\bportaria|\bregulamento|\bdiretiva|\bdirectiva|\bartigo|\bart\.|\bn\.?\s?º)[^|\n]{0,20}$/iu';

    /** «tem 12 processos», «entraram 23 leads novas», «encontrei 8 propostas de seguro». */
    private const COUNT = '/\b(?:tem|têm|tens|há|existem|entraram|chegaram|encontrei|contei|foram\s+criad[ao]s|são|total(?:\s+de)?:?)\s+(?:\p{L}+\s+){0,2}?(\d+)\s+(?:\p{L}+\s+){0,1}?'
        .'(leads?|processos?|propostas?|apólices?|clientes?|notificaç(?:ão|ões)|tickets?|comissões?|recibos?|imóveis?|reuniões?|tarefas?|contactos?)\b/iu';

    /**
     * @param  array<int, array{role?: string, content?: mixed}>  $context  the messages the model was given
     */
    public static function ungrounded(string $answer, array $context): bool
    {
        $grounding = self::grounding($context);

        return self::rowsAgainst($answer, $grounding, self::MIN_ROWS) >= self::MIN_ROWS || self::countsAgainst($answer, $grounding) > 0;
    }

    /**
     * LF-101161 — the text streamed so far already carries one record reference or count the
     * context does not back: hold the live deltas (and so the voice) until the whole answer is
     * checked. Plain prose and grounded rows keep streaming. $grounding comes from
     * {@see self::grounding()}, built once per model round.
     *
     * @param  array{text: string, alnum: string, numbers: array<int, true>}  $grounding
     */
    public static function partialUngrounded(string $partial, array $grounding): bool
    {
        if (! preg_match('/\d/', $partial)) {
            return false;
        }

        return self::rowsAgainst($partial, $grounding, 1) > 0 || self::countsAgainst($partial, $grounding) > 0;
    }

    /**
     * What may back an answer: every message the model was given, minus the results of
     * {@see self::NON_DATA_TOOLS}; plus every number a data tool returned («"returned": 23»,
     * «"total_matching": 23»), which grounds a count of any record noun.
     *
     * @param  array<int, array{role?: string, content?: mixed, tool_call_id?: string, tool_calls?: mixed}>  $context
     * @return array{text: string, alnum: string, numbers: array<int, true>}
     */
    public static function grounding(array $context): array
    {
        $nonData = [];
        foreach ($context as $message) {
            foreach ((array) ($message['tool_calls'] ?? []) as $call) {
                $name = $call['function']['name'] ?? $call['name'] ?? null;
                if (in_array($name, self::NON_DATA_TOOLS, true) && isset($call['id'])) {
                    $nonData[$call['id']] = true;
                }
            }
        }
        $text = '';
        $numbers = [];
        foreach ($context as $message) {
            if (! is_string($message['content'] ?? null)) {
                continue;
            }
            $isTool = ($message['role'] ?? null) === 'tool';
            if ($isTool && isset($nonData[$message['tool_call_id'] ?? ''])) {
                continue;
            }
            $text .= "\n".$message['content'];
            if ($isTool) {
                preg_match_all('/"[^"]*"\s*:\s*(\d+)\b/', $message['content'], $found);
                foreach ($found[1] as $number) {
                    $numbers[(int) $number] = true;
                }
            }
        }

        return ['text' => $text, 'alnum' => self::alnum($text), 'numbers' => $numbers];
    }

    /**
     * Counts of platform records the context never stated (number + record noun).
     *
     * @param  array<int, array{role?: string, content?: mixed}>  $context
     */
    public static function inventedCounts(string $answer, array $context): int
    {
        return self::countsAgainst($answer, self::grounding($context));
    }

    /** @param  array{text: string, alnum: string, numbers: array<int, true>}  $grounding */
    private static function countsAgainst(string $answer, array $grounding): int
    {
        $claims = self::counts($answer);
        if ($claims === []) {
            return 0;
        }
        // In the context any wording counts («23 leads» in an earlier answer, «leads: 23» in a page summary).
        $known = [];
        preg_match_all('/(\d+)\s+(\p{L}+)(?:\s+(\p{L}+))?|(\p{L}+)\s*:\s*(\d+)/u', $grounding['text'], $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            if (($m[1] ?? '') !== '') {
                $known[(int) $m[1].'|'.self::stem($m[2])] = true;
                if (($m[3] ?? '') !== '') {
                    $known[(int) $m[1].'|'.self::stem($m[3])] = true;   // «23 novas leads»
                }
            } else {
                $known[(int) $m[5].'|'.self::stem($m[4])] = true;
            }
        }

        return count(array_filter($claims, fn ($claim) => ! isset($known[$claim])
            && ! isset($grounding['numbers'][(int) strtok($claim, '|')])));
    }

    /** @return list<string> «23|lead» */
    private static function counts(string $answer): array
    {
        preg_match_all(self::COUNT, $answer, $matches, PREG_SET_ORDER);

        return array_map(fn ($m) => (int) $m[1].'|'.self::stem($m[2]), $matches);
    }

    /** Singular and plural compare equal: lead/leads, processo/processos, notificação/notificações. */
    private static function stem(string $noun): string
    {
        $noun = mb_strtolower($noun);
        foreach (['ções' => 'ção', 'ões' => 'ão', 'veis' => 'vel', 's' => ''] as $plural => $singular) {
            if (str_ends_with($noun, $plural)) {
                return mb_substr($noun, 0, mb_strlen($noun) - mb_strlen($plural)).$singular;
            }
        }

        return $noun;
    }

    /**
     * @param  array<int, array{role?: string, content?: mixed}>  $context
     */
    public static function inventedRows(string $answer, array $context): int
    {
        return self::rowsAgainst($answer, self::grounding($context), self::MIN_ROWS);
    }

    /** @param  array{text: string, alnum: string, numbers: array<int, true>}  $grounding */
    private static function rowsAgainst(string $answer, array $grounding, int $minRows): int
    {
        $rows = self::rows($answer);
        if (count($rows) < $minRows) {
            return 0;
        }
        $alnum = $grounding['alnum'];

        // t43 a2 MED-1 on #1686: dates (IRS/IMI deadlines), money amounts and percentages
        // (a credit simulation) and phone numbers are ordinary no-tool content; only record
        // references (proposal/process/policy numbers) count as invented on their own.
        $invented = 0;
        foreach ($rows as $row) {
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
            $after = substr($row, $offset + strlen($token), 12);
            $before = substr($row, max(0, $offset - 6), min(6, $offset));
            if (preg_match('/^\s*(?:€|%|eur\b|euros?\b)/iu', $after) || preg_match('/€\s*$/u', $before)
                || preg_match('/\d,\d{1,2}$/', $token)
                || (preg_match('/^\d{1,3}(?:[. ]\d{3})+(?:,\d+)?$/', $token) && ! self::labelled($row, $offset))) {
                continue;   // an amount: «1.234,56 €», «150 000 €», «3,5 %»
            }
            if (preg_match('/^(?:\+?351\s?)?[29]\d{2}\s?\d{3}\s?\d{3}$/', $token)) {
                continue;   // a Portuguese phone number
            }
            $references[] = self::alnum($token);
        }

        return $references;
    }

    /**
     * A grouped number glued to a word is an identifier, not an amount: «LFS.11.023» (the
     * token starts at «11.023»), «Apólice 1.234.567», «Ref-2.345» (t44 a1 delta on #1686).
     */
    private static function labelled(string $row, int $offset): bool
    {
        return (bool) preg_match('/\p{L}[.\-\/ ]$/u', substr($row, 0, $offset));
    }

    private static function alnum(string $text): string
    {
        return preg_replace('/[^\p{L}\d]+/u', '', mb_strtolower($text)) ?? '';
    }
}
