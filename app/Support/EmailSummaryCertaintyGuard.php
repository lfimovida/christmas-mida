<?php

namespace App\Support;

/**
 * B2 / R2 — a cheap lexical filter on AI email summaries, not a fidelity check.
 *
 * A summary that says confirmado/garantido/acordado (or a verb form of them),
 * not negated right before it, is accepted only when some source sentence itself affirms a confirmation of
 * the same family: not negated, not a question or a request, and sharing at
 * least one content word with the summary sentence that makes the claim. In
 * doubt it flags; a passing summary stays «não validado» either way.
 */
final class EmailSummaryCertaintyGuard
{
    /** Family => forms a summary may use to present something as settled. */
    private const CLAIMS = [
        'confirm' => 'confirm(?:ad[oa]s?|ou|aram|amos|a|am|o|ei|a[cç][aã]o|a[cç][oõ]es)',
        'garant' => 'garant(?:id[oa]s?|iu|iram|imos|e|em|o)',
        'acord' => 'acord(?:ad[oa]s?|ou|aram|amos)',
    ];

    /** Family => forms with which a source sentence affirms it (no noun, infinitive or subjunctive). */
    private const AFFIRMS = [
        'confirm' => 'confirm(?:ad[oa]s?|ou|aram|amos|a|am|o|ei)',
        'garant' => 'garant(?:id[oa]s?|iu|iram|imos|e|em|o)',
        'acord' => 'acord(?:ad[oa]s?|ou|aram|amos)',
    ];

    private const NEGATION = '/\b(?:não|nem|sem|nunca|jamais|nada|ninguém)\b/iu';

    /** Questions and requests: asking for a confirmation is not one. */
    private const REQUEST = '/\?|\b(?:pedido|pedidos|pedimos|pede|pedem|pedir|solicit\p{L}*|pode|podem|poderá|poderão|podia|podiam|poderia|poderiam|agradec\p{L}*|favor|aguard\p{L}*|precis\p{L}*|necessit\p{L}*|falta|faltam|confirmar|confirme|confirmem|confirmação|confirmações|garantir|garanta|garantam|acordar)\b/iu';

    private const STOPWORDS = ['sobre', 'entre', 'depois', 'antes', 'ainda', 'também', 'porque', 'quando', 'foram',
        'sendo', 'estão', 'serão', 'seria', 'pelos', 'pelas', 'desta', 'deste', 'dessa', 'desse', 'muito', 'todos',
        'todas', 'outro', 'outra', 'outros', 'outras', 'email', 'emails', 'recebido', 'enviado'];

    /** @param  list<string>  $sources  subject and body texts, as sent to the model */
    public static function unsupported(#[\SensitiveParameter] string $summary, #[\SensitiveParameter] array $sources): bool
    {
        $sourceSentences = [];
        foreach ($sources as $source) {
            array_push($sourceSentences, ...self::sentences((string) $source));
        }
        foreach (self::sentences($summary) as $claim) {
            foreach (self::CLAIMS as $family => $forms) {
                if (! self::affirmativeClaim($claim, $forms)) {
                    continue;
                }
                $words = self::contentWords($claim);
                $supported = false;
                foreach ($sourceSentences as $sentence) {
                    if (preg_match('/\b'.self::AFFIRMS[$family].'\b/iu', $sentence)
                        && ! preg_match(self::NEGATION, $sentence) && ! preg_match(self::REQUEST, $sentence)
                        && array_intersect($words, self::contentWords($sentence)) !== []) {
                        $supported = true;
                        break;
                    }
                }
                if (! $supported) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A form counts as a claim unless one of the four words right before it
     * negates it («a hora ainda não está confirmada»). Further back, it counts.
     */
    private static function affirmativeClaim(string $sentence, string $forms): bool
    {
        preg_match_all('/\b'.$forms.'\b/iu', $sentence, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [, $offset]) {
            preg_match_all('/\p{L}+/u', substr($sentence, 0, $offset), $before);
            if (! preg_match(self::NEGATION, implode(' ', array_slice($before[0], -4)))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        return array_values(array_filter(array_map('trim',
            preg_split('/(?<=[.!?;:])\s+|\R+/u', $text) ?: []), fn (string $s) => $s !== ''));
    }

    /** @return list<string> words of five letters or more, without the certainty families */
    private static function contentWords(string $sentence): array
    {
        preg_match_all('/\p{L}{5,}/u', mb_strtolower($sentence), $m);

        return array_values(array_filter(array_unique($m[0]), fn (string $w) => ! in_array($w, self::STOPWORDS, true)
            && ! preg_match('/^(?:confirm|garant|acord)/u', $w)));
    }
}
