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

    public const CHANNEL_UNDONE = 'Por este canal não consigo guardar nem esquecer preferências: peça-o à Mida na plataforma.';

    /**
     * A channel turn is read-only (no remember/forget tool): the «diga-me qual» /
     * «diga-me de novo» lines become one line saying where to do it.
     */
    public static function channelReadOnly(string $content): string
    {
        $content = str_replace([self::FORGET_UNDONE, self::REMEMBER_UNDONE], self::CHANNEL_UNDONE, $content);
        $line = preg_quote(self::CHANNEL_UNDONE, '/');

        return preg_replace('/'.$line.'(\s*'.$line.')+/u', self::CHANNEL_UNDONE, $content) ?? $content;
    }

    /**
     * «Esquece isso», «esqueça a preferência», «apaga essa memória»: an order to
     * Mida (imperative/infinitive) WITH an object. Never the user's own
     * «esqueci-me de anexar», «esqueceu», «não te esqueças», nor a bare
     * «Esquece, já resolvi» (t3z review of #1359).
     */
    public static function forgetRequest(string $userText): bool
    {
        $text = self::ascii($userText);
        $text = preg_replace('/\b(nao|nunca) (te |se |lhe )?esquec\w*/', ' ', $text) ?? $text;

        return (bool) preg_match(
            '/\b(esquece|esqueca|esquecer|esquecas)( te| se)? (isso|isto|aquilo|essa|esta|esse|este|o que (eu )?te disse|o que (eu )?lhe disse|o que (eu )?disse|a minha|as minhas|o meu|a preferencia|as preferencias|da memoria|que (eu )?prefiro|que (eu )?gosto)\b'
            .'|\b(apaga|apague|remove|remova|elimina|elimine|limpa|limpe)\b.{0,30}\b(memoria|memorias|preferencia|preferencias)\b'
            .'|\bdeixa de te lembrar|\bdeixe de se lembrar/',
            $text,
        );
    }

    /**
     * «Lembra-te (de) que…», «memoriza…», «não te esqueças de que…»; «guarda» or
     * «fica a saber» only with memory words: «Guarda isto no processo 5047» or
     * «Fica a saber que o cliente pagou» are business turns, not preferences.
     * LF-1911: «memorizar» only as an order (memoriza, memorize, memorizar,
     * memorizes) or «fique memorizado que…»; «Que preferências tens
     * memorizadas?» or «o que memorizaste?» READ the memory, and treating them
     * as a request turned the model's true answer into REMEMBER_UNDONE.
     */
    public static function rememberRequest(string $userText): bool
    {
        return (bool) preg_match(
            '/\b(lembra te|lembre se|(nao|nunca) (te|se) esquec\w*)( de)? que\b|\bmemoriz(a|e|ar|as|es|em)\b|\bfi(ca|que|quem) memorizad[oa]s? que\b|\btenhas? memorizad[oa]s? que\b'
            .'|\b(lembra te|lembre se)\b.{0,30}\b(proximas conversas|a partir de agora|de agora em diante)\b'
            .'|\b(guarda|guarde|regista|registe|fica a saber|fique a saber)\b.{0,60}\b(memoria|preferencia|preferencias|a partir de agora|de agora em diante)\b/',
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
     * @param  bool  $hasMemories  the user still has stored preferences after the turn (forget-undone
     *                            line; with any left, a «nada guardado» sentence may be true and stays)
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
        $content = preg_replace_callback('/[^.!?…\n]+[.!?…]*/u', function (array $m) use (&$placed, $lines, $forgotten, $hasMemories): string {
            $kind = self::claimKind($m[0]) ?? ($forgotten > 0 && ! $hasMemories && self::deniesForgetting($m[0]) ? 'forget' : null);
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
        // LF-101081 F2: a model that ran remember/forget and then wrote nothing
        // (DEV deepseek 18/11: 6 remember calls, empty answer) would show «Não
        // consegui gerar uma resposta»; what the tool did is the answer.
        // A preference learned without being asked stays silent even then: only
        // a forget (always asked for) confirms an empty reply on its own.
        $asked = $askedForget || $askedRemember || ($content === '' && $forgotten > 0);
        $lead = [];
        if (! $placed['forget'] && $forgotten > 0 && $asked) {
            $lead[] = $forgetLine;
        }
        if (! $placed['remember'] && $remembered !== [] && $asked) {
            $lead[] = $rememberLine;
        }

        return trim(implode(' ', $lead)."\n\n".$content);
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
        // Mida's own first person or a passive about a preference — never «se se
        // esqueceu de anexar» (the user) nor «esqueci-me de mencionar».
        $memoryWord = '(preferencia|preferencias|memoria|memorias)';
        if (preg_match('/\b(vou esquecer|ja esqueci|esqueci (a|as|o|os|essa|esta|esse|este|isso|isto|aquilo|que)|esquecid[oa]s?)\b'
            .'|\bdeix(o|ei|arei) de (ter em conta|me lembrar|considerar)\b'
            .'|\b(apaguei|removi|eliminei|limpei|vou apagar|vou remover|apagad[oa]s?|removid[oa]s?|eliminad[oa]s?)\b.{0,40}\b'.$memoryWord.'\b'
            .'|\b'.$memoryWord.'\b.{0,40}\b(apagad[oa]s?|removid[oa]s?|eliminad[oa]s?)\b/', $text)) {
            return 'forget';
        }
        // «guardado/registei/anotado» alone is a process write or a filed
        // document: only memory vocabulary makes it a memory claim.
        if (preg_match('/\bmemoriz\w*|\bvou lembrar me\b|\blembrar me ei\b|\bvou ter (isso|isto) em conta\b'
            .'|\b(guardei|guardad[oa]s?|guardarei|vou guardar|registei|registad[oa]s?|anotei|anotad[oa]s?|tomei nota)\b.{0,40}\b('.$memoryWord.'|que prefere|que gosta)\b'
            .'|\b'.$memoryWord.'\b.{0,40}\b(guardad[oa]s?|registad[oa]s?|anotad[oa]s?)\b/', $text)) {
            return 'remember';
        }

        return null;
    }

    /**
     * LF-101081 F1: «não tinha nenhuma preferência guardada, não foi preciso
     * apagar nada», «a minha memória está vazia». Only consulted when forget
     * DID delete this turn (Azure and deepseek on DEV 18/11: several forget
     * calls, the later ones find nothing and the model reports the last one).
     * Only when NO preference is left: forget is exact-key, so a denial about
     * one still stored can be true (t44 a1 on #1527).
     */
    public static function deniesForgetting(string $sentence): bool
    {
        if (str_contains($sentence, '?')) {
            return false;
        }
        $text = self::ascii($sentence);

        return (bool) preg_match('/\b(nao|nenhum|nenhuma|nada)\b/', $text)
            && (bool) preg_match('/\b(preferencia|preferencias|memoria|memorias)\b.{0,40}\b(guardad[oa]s?|vazia|registad[oa]s?)\b'
                .'|\bnada (para|a) (esquecer|apagar|remover)\b|\b(necessario|preciso) (apagar|esquecer|remover)\b|\bmemoria (esta|estava) vazia\b/', $text);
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
