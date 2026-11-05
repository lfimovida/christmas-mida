<?php

namespace App\Services\Mida;

/**
 * Tool results carry machine status codes for the model (status, fallback_status,
 * disabled_sources...). The model sometimes copies them into its answer (DEV
 * 29/10: a user read «no_corpus» in an answer about required documents). The
 * final answer is rewritten here so the user only ever reads pt-PT words.
 *
 * Snake_case codes are replaced wherever they stand as a word: no pt-PT text
 * uses them. Plain English codes (disabled, failed...) are ordinary words, so
 * they are replaced only when written as a code: `disabled`, "status: failed".
 */
final class MidaInternalCodes
{
    /** Codes that never occur in prose, replaced wherever they appear as a word. */
    private const SNAKE = [
        'no_corpus' => 'sem conteúdo indexado',
        'no_matches' => 'sem resultados relevantes',
        'missing_fields' => 'faltam dados obrigatórios',
        'invalid_fields' => 'há dados inválidos',
        'already_running' => 'em atualização',
        'dre_fallback' => 'via Diário da República',
        'disabled_sources' => 'fontes desativadas',
        'direct_source_status' => 'estado da fonte direta',
        'direct_corpus_status' => 'estado da fonte direta',
        'direct_source' => 'fonte direta',
        'fallback_status' => 'estado da fonte complementar',
        'source_route' => 'origem da pesquisa',
        'returned_passages' => 'excertos devolvidos',
        'distinct_documents' => 'documentos distintos',
    ];

    /** Codes that are also English words: replaced only in code form. */
    private const WORDS = [
        'disabled' => 'desativada',
        'unavailable' => 'indisponível',
        'failed' => 'com erro',
        'ready' => 'disponível',
        'success' => 'com resultados',
    ];

    /**
     * LF-1592 — nomes internos de rotas («academy.trainee.contract»). Só se
     * trocam os que são MESMO o nome de uma rota registada (por isso «e.g.» ou
     * «lfimovida.pt» ficam). A página que a Mida sabe abrir passa ao nome
     * humano; as outras ficam «a página correspondente».
     */
    private static function routeNames(string $text): string
    {
        if (! str_contains($text, '.')) {
            return $text;
        }
        try {
            $names = \Illuminate\Support\Facades\Route::getRoutes()->getRoutesByName();
        } catch (\Throwable) {
            return $text; // sem aplicação (testes unitários puros)
        }

        return preg_replace_callback(
            '/(\b(?:a |da |na |pela )?rota\s+)?([`«"\']?)(?<![\p{L}\p{N}_\/.-])([a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)+)(?![\p{L}\p{N}_-])([`»"\']?)/u',
            function (array $m) use ($names): string {
                if (! isset($names[$m[3]])) {
                    return $m[0];
                }
                $label = MidaPageContext::pageName($m[3]);
                if ($m[1] !== '') {
                    return $label !== null ? 'a página «'.$label.'»' : 'a página correspondente';
                }

                return $label !== null ? '«'.$label.'»' : 'a página correspondente';
            },
            $text,
        ) ?? $text;
    }

    public static function humanize(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $text = self::routeNames($text);
        $all = self::SNAKE + self::WORDS;
        // Longest first, so direct_source_status is never read as direct_source.
        $codes = array_keys($all);
        usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));
        $alternation = implode('|', array_map(fn ($code) => preg_quote($code, '/'), $codes));
        // `code`, "code", 'code' and «code», with or without «status:» before it.
        $text = preg_replace_callback(
            '/(?:\bstatus\s*[:=]\s*)?(?:`|"|\'|«)('.$alternation.')(?:`|"|\'|»)/u',
            fn (array $m) => $all[$m[1]],
            $text,
        );
        // «status: failed» without quotes.
        $text = preg_replace_callback(
            '/\bstatus\s*[:=]\s*('.$alternation.')(?![\p{L}\p{N}_])/u',
            fn (array $m) => $all[$m[1]],
            $text,
        );
        $snake = array_values(array_filter($codes, fn ($code) => isset(self::SNAKE[$code])));

        return preg_replace_callback(
            '/(?<![\p{L}\p{N}_\/.-])('.implode('|', array_map(fn ($code) => preg_quote($code, '/'), $snake)).')(?![\p{L}\p{N}_])/u',
            fn (array $m) => self::SNAKE[$m[1]],
            $text,
        );
    }
}
