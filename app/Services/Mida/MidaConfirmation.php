<?php

namespace App\Services\Mida;

use SensitiveParameter;

/**
 * Is a user's message an unambiguous confirmation of a pending Mida action?
 *
 * A prefix check («começa por sim/ok») accepted «sim, mas não confirme nem
 * adicione essa nota». This parser accepts a message only when every word is
 * on a short allowlist of pt-PT agreement, politeness and naming words, with at
 * least one word that agrees. A negation, a condition («se», «caso»,
 * «depois»), a time («amanhã»), a question or any other request («e muda
 * também…») is not on the list, so the message is not a confirmation and the
 * user is asked again. False negatives only cost one more question.
 *
 * The message may name action references (M-XXXX) printed by the server in the
 * action block (MidaWriteGate::block); they are returned upper-cased.
 *
 * Only words that say «do it» agree: sim, confirmo, avança, grava, executa,
 * concordo and the phrases «pode avançar», «pode seguir», «de acordo», «está
 * bem». Acknowledgements («ok», «certo», «perfeito», «claro», «obrigado»)
 * are allowed next to one of them but never confirm on their own: «ok
 * obrigado» closes a conversation, it does not approve a write. Emoji and
 * other symbols are refused («sim 👎»): only letters, digits and plain
 * punctuation can make up a confirmation.
 *
 * «pois sim» is pt-PT sarcasm, so «pois» is not on the list. After «pode»,
 * «podes» or «consegue» an infinitive asks rather than agrees («podes
 * confirmar» is a question once speech recognition drops the «?»): only the
 * fixed phrases «pode avançar» and «pode seguir», or another agreeing word
 * («sim, pode gravar»), confirm.
 */
final class MidaConfirmation
{
    public const REFERENCE_PATTERN = '/\bM-([A-Z0-9]{4})\b/iu';

    private const MAX_LENGTH = 120;

    /** Phrases that agree, removed before the word check. */
    private const AGREEING_PHRASES = [
        'pode avançar', 'pode avancar', 'pode seguir', 'está bem', 'esta bem', 'tá bem', 'ta bem',
        'de acordo', 'com certeza',
    ];

    /** Politeness, removed before the word check. */
    private const NEUTRAL_PHRASES = ['se faz favor', 'por favor', 'muito obrigado', 'muito obrigada'];

    private const AGREEING = [
        'sim', 'confirmo', 'confirma', 'confirme', 'confirmado', 'confirmada', 'confirmar',
        'avança', 'avance', 'avançar', 'avanca', 'avancar',
        'grava', 'grave', 'gravar', 'guarda', 'guarde', 'guardar', 'executa', 'execute', 'executar', 'concordo',
    ];

    private const NEUTRAL = [
        'a', 'o', 'essa', 'esta', 'esse', 'este', 'isso', 'isto', 'já', 'agora', 'mesmo', 'então',
        'obrigado', 'obrigada', 'sff', 'pf', 'favor', 'ação', 'acção', 'nota', 'alteração', 'mudança',
        'prioridade', 'etapa', 'fase', 'registo', 'tarefa', 'referência', 'ref',
        // Acknowledgements: allowed beside an agreeing word, never alone.
        'ok', 'okay', 'certo', 'claro', 'perfeito', 'pode', 'podes', 'podia', 'podias', 'consegue', 'consegues',
    ];

    private const MODALS = ['pode', 'podes', 'podia', 'podias', 'consegue', 'consegues'];

    private const INFINITIVES = ['confirmar', 'avançar', 'avancar', 'gravar', 'guardar', 'executar'];

    /**
     * @return list<string>|null the references named (possibly none), or null
     *                           when the message is not an unambiguous confirmation
     */
    public static function parse(#[SensitiveParameter] string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH || str_contains($text, '?')
            || preg_match('/[^\p{L}\p{N}\s.,;:!\-«»"\'()]/u', $text)) {
            return null;
        }
        preg_match_all(self::REFERENCE_PATTERN, $text, $matches);
        $references = array_values(array_unique(array_map(fn ($ref) => 'M-'.mb_strtoupper($ref), $matches[1])));
        $rest = ' '.mb_strtolower(preg_replace(self::REFERENCE_PATTERN, ' ', $text)).' ';
        $rest = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $rest);
        $agrees = false;
        foreach (self::AGREEING_PHRASES as $phrase) {
            if (str_contains($rest, ' '.$phrase.' ')) {
                $agrees = true;
                $rest = str_replace(' '.$phrase.' ', ' ', $rest);
            }
        }
        foreach (self::NEUTRAL_PHRASES as $phrase) {
            $rest = str_replace(' '.$phrase.' ', ' ', $rest);
        }
        $words = preg_split('/\s+/u', trim($rest), -1, PREG_SPLIT_NO_EMPTY);
        $asks = array_intersect($words, self::MODALS) !== [];
        foreach ($words as $word) {
            if ($asks && in_array($word, self::INFINITIVES, true)) {
                continue;
            }
            if (in_array($word, self::AGREEING, true)) {
                $agrees = true;
            } elseif (! in_array($word, self::NEUTRAL, true)) {
                return null;
            }
        }

        return $agrees ? $references : null;
    }

    public static function isConfirmation(#[SensitiveParameter] string $text): bool
    {
        return self::parse($text) !== null;
    }
}
