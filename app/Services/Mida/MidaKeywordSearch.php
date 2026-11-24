<?php

namespace App\Services\Mida;

use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * LF-101135 — a segunda via das pesquisas da Mida quando o Azure dos embeddings
 * falha na pergunta (timeout, 5xx, 429 depois das tentativas, sem configuração).
 *
 * Com MIDA_SEARCH_KEYWORD_FALLBACK desligado (omissão) nada muda: a falha sobe
 * como sempre. Ligado, `queryVector()` devolve null e o serviço pontua os MESMOS
 * excertos (os mesmos filtros de fonte, papel, publicação e consentimento, que
 * correm antes e depois desta chamada) por palavras em vez de por semelhança.
 * Sem rede, sem outro fornecedor: os dados não saem do servidor.
 */
final class MidaKeywordSearch
{
    /** Marca de cada resultado achado por palavras (`match` no resultado). */
    public const MATCH = 'keyword';

    /** A nota que as ferramentas juntam quando a pesquisa foi por palavras. */
    public const NOTE = 'A pesquisa semântica está indisponível neste momento: estes resultados vêm de uma pesquisa por palavras '
        .'(menos precisa). Use-os só se responderem à pergunta e diga que a pesquisa foi limitada.';

    /** Palavras sem peso numa pergunta em português. */
    private const STOPWORDS = [
        'a', 'ao', 'aos', 'as', 'com', 'como', 'da', 'das', 'de', 'do', 'dos', 'e', 'em', 'entre', 'era', 'essa', 'esse',
        'esta', 'este', 'eu', 'foi', 'ha', 'isso', 'isto', 'ja', 'mais', 'mas', 'me', 'mesmo', 'na', 'nas', 'nao', 'no',
        'nos', 'num', 'numa', 'o', 'os', 'ou', 'para', 'pela', 'pelas', 'pelo', 'pelos', 'por', 'qual', 'quais', 'quando',
        'que', 'quem', 'se', 'sem', 'ser', 'sao', 'seu', 'sua', 'tem', 'ter', 'um', 'uma', 'umas', 'uns', 'onde', 'posso',
        'pode', 'devo', 'diz', 'sobre', 'fazer', 'faco', 'queria', 'quero', 'saber', 'mida',
    ];

    /** Did a search in the current tool call take the keyword path? (MidaToolRegistry::execute) */
    private static bool $used = false;

    public static function reset(): void
    {
        self::$used = false;
    }

    /** True once if a search fell back since the last reset(); clears the flag. */
    public static function takeUsed(): bool
    {
        $used = self::$used;
        self::$used = false;

        return $used;
    }

    /**
     * The tool result the model reads, told that it came from the keyword path.
     *
     * @param  array{ok: bool, content: string}  $result
     */
    public static function annotate(array $result): array
    {
        if (! ($result['ok'] ?? false)) {
            return $result;
        }
        $data = json_decode((string) ($result['content'] ?? ''), true);
        if (! is_array($data)) {
            return $result;
        }
        $data['search_mode'] = self::MATCH;
        $data['search_note'] = self::NOTE;
        $result['content'] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $result;
    }

    public static function enabled(): bool
    {
        return (bool) config('services.mida.search_fallback.keyword', false);
    }

    public static function minScore(): float
    {
        return min(1.0, max(0.0, (float) config('services.mida.search_fallback.keyword_min_score', 0.5)));
    }

    /**
     * O vetor da pergunta, ou null quando o embedding falhou e a segunda via
     * está ligada (o serviço pesquisa então por palavras). Desligada, a falha
     * sobe como antes. Uma pergunta sem termos úteis também sobe: por palavras
     * não haveria nada a procurar.
     */
    public static function queryVector(MidaEmbedder $embedder, #[SensitiveParameter] string $query, string $source): ?array
    {
        try {
            return $embedder->embedOne($query);
        } catch (Exception $e) {
            if (! self::enabled() || self::terms($query) === []) {
                throw $e;
            }
            // Nunca a pergunta nem a mensagem (pode trazer o URL): a fonte e a classe.
            Log::warning('Mida search: embeddings failed, keyword fallback used', ['source' => $source, 'error' => $e::class]);
            self::$used = true;

            return null;
        }
    }

    /**
     * Fração dos termos da pergunta presentes no texto (0-1). Um termo conta
     * quando é uma palavra do texto ou o começo de uma (seguro → seguros);
     * acentos e maiúsculas não contam.
     */
    public static function score(#[SensitiveParameter] string $query, #[SensitiveParameter] string $text): float
    {
        $terms = self::terms($query);
        if ($terms === []) {
            return 0.0;
        }
        $words = array_flip(self::words($text));
        if ($words === []) {
            return 0.0;
        }
        $found = 0;
        foreach ($terms as $term) {
            if (isset($words[$term])) {
                $found++;

                continue;
            }
            if (mb_strlen($term) >= 4) {
                foreach ($words as $word => $_) {
                    if (str_starts_with((string) $word, $term)) {
                        $found++;

                        break;
                    }
                }
            }
        }

        return round($found / count($terms), 4);
    }

    /** @return list<string> os termos úteis da pergunta, sem repetições */
    public static function terms(#[SensitiveParameter] string $query): array
    {
        $stop = array_flip(self::STOPWORDS);

        return array_values(array_unique(array_filter(
            self::words($query),
            fn (string $w) => ! isset($stop[$w]) && (mb_strlen($w) >= 3 || ctype_digit($w)),
        )));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $folded = mb_strtolower(Str::ascii($text));
        preg_match_all('/[a-z0-9]+/', $folded, $m);

        return $m[0];
    }
}
