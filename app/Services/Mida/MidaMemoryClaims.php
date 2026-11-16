<?php

namespace App\Services\Mida;

use Illuminate\Support\Str;

/**
 * LF-100935 — «vou esquecer» sem chamar forget.
 *
 * Round 7 on DEV: «Esquece isso, afinal prefiro respostas normais.» got «Vou
 * esquecer a preferência por respostas curtas…» with ZERO tool calls, and the
 * memory stayed (every later conversation kept the short answers). On three
 * other roles forget ran but the reply named the opposite preference («Já
 * esqueci a preferência de respostas detalhadas»).
 *
 * Same idea as the navigation guard (MidaNavigation::claims): a memory claim in
 * the model's text is never the confirmation. André 16/11, option a:
 *   • the user asks to forget and the model did not call forget → the chat
 *     service asks the model once more, with the stored keys, to call it
 *     (MidaChatService);
 *   • a remember/forget that SUCCEEDED → the server writes the confirmation
 *     from the tool result, replacing the model's own memory sentences;
 *   • asked, nothing succeeded, and the reply still claims it → those
 *     sentences become one honest line.
 *
 * Pure text functions: everything here is unit-tested without a database.
 */
class MidaMemoryClaims
{
    public const FORGET_UNDONE = 'Não esqueci nenhuma preferência: diga-me qual quer que esqueça.';

    public const FORGET_NOTHING_STORED = 'Não tenho nenhuma preferência sua guardada, por isso não havia nada para esquecer.';

    public const REMEMBER_UNDONE = 'Não ficou memorizado: diga-me de novo a preferência que quer que guarde.';

    /** «Esquece isso», «esqueça a preferência», «apaga essa memória» — never «não te esqueças». */
    public static function forgetRequest(string $userText): bool
    {
        $text = self::ascii($userText);
        $text = preg_replace('/\b(nao|nunca) (te |se |lhe )?esquec\w*/', ' ', $text) ?? $text;

        return (bool) preg_match('/\besquec\w*|\b(apaga|apague|remove|remova|elimina|elimine)\b.{0,20}\b(memoria|preferencia)|\bdeixa de te lembrar|\bdeixe de se lembrar/', $text);
    }

    /** «Lembra-te de que…», «memoriza», «não te esqueças de que…», «fica a saber». */
    public static function rememberRequest(string $userText): bool
    {
        return (bool) preg_match(
            '/\b(lembra te|lembre se|memoriza|memorize|memorizar|fica a saber|fique a saber|(nao|nunca) (te|se) esquec\w*|guarda (isto|isso|que|na memoria)|guarde (isto|isso|que|na memoria))\b/',
            self::ascii($userText),
        );
    }

    /**
     * Rewrite the model's memory sentences.
     *
     * @param  int  $forgotten  how many forget calls deleted something this turn.
     *                          The value itself is never quoted: forget erases the
     *                          answers that showed it, and the confirmation must not
     *                          write it back into the history.
     * @param  list<string>  $remembered  values the remember tool stored this turn
     * @param  bool  $hasMemories  the user still has stored preferences (for the forget-undone line)
     */
    public static function rewrite(string $content, string $userText, int $forgotten, array $remembered, bool $hasMemories): string
    {
        $askedForget = self::forgetRequest($userText);
        $askedRemember = self::rememberRequest($userText);

        $forgetLine = null;
        if ($forgotten > 0) {
            $forgetLine = $forgotten > 1 ? 'Esqueci essas preferências.' : 'Esqueci essa preferência.';
        } elseif ($askedForget) {
            $forgetLine = $hasMemories ? self::FORGET_UNDONE : self::FORGET_NOTHING_STORED;
        }
        $rememberLine = null;
        if ($remembered !== []) {
            $rememberLine = 'Fica memorizado: '.self::quoteList($remembered).'.';
        } elseif ($askedRemember) {
            $rememberLine = self::REMEMBER_UNDONE;
        }

        $placed = ['forget' => false, 'remember' => false];
        $lines = ['forget' => $forgetLine, 'remember' => $rememberLine];
        $content = preg_replace_callback('/[^.!?…\n]+[.!?…]*/u', function (array $m) use (&$placed, $lines): string {
            $kind = self::claimKind($m[0]);
            if ($kind === null || $lines[$kind] === null) {
                return $m[0];
            }
            $lead = preg_match('/^\s+/u', $m[0], $ws) ? $ws[0] : '';
            if ($placed[$kind]) {
                return $lead === '' ? '' : ' ';
            }
            $placed[$kind] = true;

            return $lead.$lines[$kind];
        }, $content) ?? $content;
        $content = trim(preg_replace(['/[ \t]{2,}/', '/ +\n/', '/\n{3,}/'], [' ', "\n", "\n\n"], $content) ?? $content);

        // A memory change the user asked for and the model did not mention: the
        // server's confirmation goes first. A preference learned without being
        // asked stays silent (the prompt: «confirme apenas quando ele o pediu»),
        // and the «not done» lines only ever REPLACE a claim: a refusal or a
        // «qual quer que esqueça?» already says it.
        $asked = $askedForget || $askedRemember;
        $lead = [];
        if (! $placed['forget'] && $forgotten > 0 && $asked) {
            $lead[] = $forgetLine;
        }
        if (! $placed['remember'] && $remembered !== [] && $asked) {
            $lead[] = $rememberLine;
        }

        return ltrim(implode(' ', $lead)."\n\n".$content);
    }

    /**
     * 'forget' or 'remember' when the sentence affirms a memory action; null for
     * a question, a negation («não guardo esse tipo de dados») or anything else.
     */
    public static function claimKind(string $sentence): ?string
    {
        if (str_contains($sentence, '?')) {
            return null;
        }
        $text = self::ascii($sentence);
        if (preg_match('/\b(nao|nunca|nenhum|nenhuma|nada)\b/', $text)) {
            return null;
        }
        if (preg_match('/\besquec\w*|\bdeix(o|ei|arei) de (ter em conta|me lembrar|considerar)\b/', $text)) {
            return 'forget';
        }
        if (preg_match('/\b(memoriz\w*|guardei|guardado|guardada|guardarei|vou guardar|registei|registado|registada|anotei|anotado|anotada|tomei nota|vou lembrar me|lembrar me ei|vou ter em conta|vou passar a)\b/', $text)) {
            return 'remember';
        }

        return null;
    }

    /** @param  list<string>  $values */
    private static function quoteList(array $values): string
    {
        $quoted = array_map(fn ($v) => '«'.$v.'»', array_values(array_unique(array_map(fn ($v) => rtrim(trim($v), '.'), $values))));

        return count($quoted) > 1 ? implode(', ', array_slice($quoted, 0, -1)).' e '.end($quoted) : $quoted[0];
    }

    private static function ascii(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) Str::ascii($text))) ?? '');
    }
}
