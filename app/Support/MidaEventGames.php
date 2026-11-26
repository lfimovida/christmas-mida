<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * LF-1737 — os jogos que a Mida dinamiza no jantar de Natal (modo evento).
 *
 * A lista vem de MIDA_EVENT_GAMES (JSON, ou JSON em base64) e, sem ela, do
 * ficheiro resources/mida/event-games.json. Quando os jogos do Francisco
 * chegam, muda-se o ficheiro (ou a variável) e faz-se o redeploy: não há
 * código a mudar. Uma lista que não se lê nunca deixa o palco sem jogos:
 * volta à do ficheiro e fica um aviso no log.
 *
 * Forma de cada jogo (só «title» é obrigatório):
 *   {"key": "quiz", "title": "Quiz de Natal", "button": "Quiz de Natal",
 *    "rules": "…", "points": 1, "closing": "…",
 *    "questions": [{"question": "…", "answer": "…", "options": ["…"], "points": 2}]}
 * Um jogo sem perguntas é conduzido pelas regras (ex.: «Adivinha quem»).
 *
 * Nada disto é guardado: a pontuação vive na conversa e no palco
 * (MidaEventMode::SCORE_TOOL), como os nomes de greet_guest.
 */
final class MidaEventGames
{
    public const MAX_GAMES = 12;

    public const MAX_QUESTIONS = 60;

    public const MAX_TEXT = 600;

    public const MAX_POINTS = 100;

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $cache = null;

    private static ?string $cacheKey = null;

    public static function defaultPath(): string
    {
        return resource_path('mida/event-games.json');
    }

    /** @return array<int, array{key: string, title: string, button: string, rules: string, points: int, closing: string, questions: array<int, array{question: string, answer: string, options: string[], points: int}>}> */
    public static function all(): array
    {
        $raw = trim((string) config('services.mida.event_games', ''));
        $key = md5($raw.'|'.self::defaultPath());
        if (self::$cache !== null && self::$cacheKey === $key) {
            return self::$cache;
        }

        $games = $raw !== '' ? self::parse(self::decode($raw)) : null;
        if ($raw !== '' && $games === null) {
            Log::warning('LF-1737: MIDA_EVENT_GAMES is not a valid games list; using resources/mida/event-games.json.');
        }
        if ($games === null) {
            $file = @file_get_contents(self::defaultPath());
            $games = is_string($file) ? self::parse(json_decode($file, true)) : null;
        }

        self::$cacheKey = $key;

        return self::$cache = $games ?? [];
    }

    public static function flush(): void
    {
        self::$cache = null;
        self::$cacheKey = null;
    }

    /** JSON tal como está, ou JSON em base64 (mais fácil de pôr numa variável de ambiente). */
    private static function decode(string $raw): mixed
    {
        $json = json_decode($raw, true);
        if ($json === null && preg_match('/^[A-Za-z0-9+\/=\s]+$/', $raw) === 1) {
            $decoded = base64_decode($raw, true);
            $json = is_string($decoded) ? json_decode($decoded, true) : null;
        }

        return $json;
    }

    /** @return array<int, array<string, mixed>>|null null = não é uma lista de jogos */
    public static function parse(mixed $data): ?array
    {
        if (is_array($data) && isset($data['games'])) {
            $data = $data['games'];
        }
        if (! is_array($data) || ! array_is_list($data)) {
            return null;
        }
        $games = [];
        $keys = [];
        foreach (array_slice($data, 0, self::MAX_GAMES) as $i => $game) {
            if (! is_array($game)) {
                continue;
            }
            $title = self::text($game['title'] ?? '', 80);
            if ($title === '') {
                continue;
            }
            $key = preg_replace('/[^a-z0-9-]+/', '-', mb_strtolower(self::text($game['key'] ?? '', 40) ?: 'jogo-'.($i + 1))) ?: 'jogo-'.($i + 1);
            $key = trim($key, '-') ?: 'jogo-'.($i + 1);
            while (in_array($key, $keys, true)) {
                $key .= '-'.($i + 1);
            }
            $keys[] = $key;
            $points = self::points($game['points'] ?? 1, 1);
            $questions = [];
            foreach (array_slice(is_array($game['questions'] ?? null) ? array_values($game['questions']) : [], 0, self::MAX_QUESTIONS) as $q) {
                $q = is_string($q) ? ['question' => $q] : $q;
                if (! is_array($q) || ($question = self::text($q['question'] ?? '', self::MAX_TEXT)) === '') {
                    continue;
                }
                $options = array_values(array_filter(array_map(
                    static fn ($o) => self::text($o, 120),
                    array_slice(is_array($q['options'] ?? null) ? array_values($q['options']) : [], 0, 8),
                ), static fn (string $o) => $o !== ''));
                $questions[] = [
                    'question' => $question,
                    'answer' => self::text($q['answer'] ?? '', 300),
                    'options' => $options,
                    'points' => self::points($q['points'] ?? $points, $points),
                ];
            }
            $games[] = [
                'key' => $key,
                'title' => $title,
                'button' => self::text($game['button'] ?? '', 40) ?: $title,
                'rules' => self::text($game['rules'] ?? '', 2000),
                'points' => $points,
                'closing' => self::text($game['closing'] ?? '', self::MAX_TEXT),
                'questions' => $questions,
            ];
        }

        return $games === [] ? null : $games;
    }

    private static function text(mixed $value, int $max): string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            return '';
        }

        return mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $value) ?? ''), 0, $max);
    }

    private static function points(mixed $value, int $default): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value))
            ? max(0, min(self::MAX_POINTS, (int) $value)) : $default;
    }

    /** Os botões do palco: um por jogo, com a frase que diz à Mida para começar. @return array<int, array{key: string, label: string, message: string}> */
    public static function buttons(): array
    {
        return array_map(static fn (array $g) => [
            'key' => $g['key'],
            'label' => $g['button'],
            'message' => 'Vamos jogar «'.$g['title'].'»! Apresenta o jogo, explica as regras e começa.',
        ], self::all());
    }

    /** A parte JOGOS do prompt do evento: o guião de cada jogo e como os conduzir. */
    public static function promptBlock(): string
    {
        $games = self::all();
        if ($games === []) {
            return '';
        }
        $out = 'JOGOS — é a Mida que os conduz, por voz, para a sala inteira. Os jogos são SÓ estes, pela ordem da lista (se lhe pedirem outro, proponha um destes). '
            .'COMO CONDUZIR UM JOGO: (a) anuncie o jogo com entusiasmo e explique as regras em 1-2 frases; (b) se o jogo tem perguntas, faça-as UMA de cada vez, pela ordem do guião, lendo a pergunta (e as opções, se as houver) e depois PARE e espere pela resposta — nunca responda à sua própria pergunta na mesma mensagem; '
            .'(c) quando alguém responder, peça o nome (ou a equipa) se não o disse, diga se acertou e qual era a resposta certa, numa frase; '
            .'(d) as respostas chegam por transcrição automática de voz: aceite respostas com o mesmo sentido ou parecidas no som; se não perceber, peça para repetir; se ninguém souber, diga a resposta e passe à seguinte; '
            .'(e) PONTUAÇÃO: quando alguém ganha pontos, chame update_score com a pontuação TOTAL de cada participante neste jogo (não só os pontos novos), para o ecrã mostrar o quadro; diga os pontos em voz alta de vez em quando, sem ler o quadro todo a cada pergunta; '
            .'(f) não repita perguntas já feitas nesta conversa; quando acabarem as perguntas, anuncie quem ganhou, dê os parabéns e diga a frase de fecho (se houver); depois proponha o jogo seguinte da lista, sem o começar antes de a sala dizer que sim; '
            .'(g) se pedirem «próxima», «outra» ou «passa», passe à pergunta seguinte; se pedirem a pontuação, diga-a; se pedirem para parar, pare e volte à conversa. '
            .'A resposta certa de cada pergunta está no guião só para si: NUNCA a diga antes de alguém responder. Se uma pergunta não tiver resposta no guião, é de opinião ou de brincadeira: aplauda qualquer resposta. ';
        foreach ($games as $n => $g) {
            $out .= 'JOGO '.($n + 1).' — «'.$g['title'].'»'.($g['rules'] !== '' ? '. Regras: '.$g['rules'] : '').'. Pontos por resposta certa: '.$g['points'].'. ';
            foreach ($g['questions'] as $q => $question) {
                $out .= 'P'.($q + 1).': '.$question['question']
                    .($question['options'] !== [] ? ' Opções: '.implode(' / ', $question['options']).'.' : '')
                    .($question['answer'] !== '' ? ' [Resposta certa, só para si: '.$question['answer'].']' : '')
                    .($question['points'] !== $g['points'] ? ' ('.$question['points'].' pontos)' : '').' ';
            }
            if ($g['closing'] !== '') {
                $out .= 'Fecho: '.$g['closing'].' ';
            }
        }

        return $out;
    }
}
