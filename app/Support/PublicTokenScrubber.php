<?php

namespace App\Support;

/**
 * LF-100645 — troca o código dos links públicos por `:token` em qualquer texto
 * (URL, query string, Referer, mensagem de breadcrumb) antes de o evento sair
 * para o GlitchTip. Espelha resources/js/lib/sentryScrub.js: a lista de
 * prefixos tem de ser a mesma nos dois (há um teste que as compara).
 */
class PublicTokenScrubber
{
    /** Prefixos de /publico (e do antigo /public) cujo segmento seguinte é o código do link. */
    public const PUBLIC_PREFIXES = [
        'simulacoes', 'rgpd', 'rgpd-imobiliario', 'rgpd-seguro', 'contrato-angariacao', 'documentos-imovel',
        'proposta-imovel', 'propostas-imovel', 'cpcv-imobiliario', 'docs', 'resposta', 'escolha',
        // LF-1773 — preferências de contacto do cliente de seguros.
        'contacto',
    ];

    /** Parâmetros de query cujo valor identifica ou autoriza alguém. */
    public const SENSITIVE_QUERY_PARAMS = ['email', 'signature', 'token'];

    public static function scrub(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $prefixes = implode('|', array_map(fn ($p) => preg_quote($p, '#'), self::PUBLIC_PREFIXES));
        $params = implode('|', self::SENSITIVE_QUERY_PARAMS);

        return (string) preg_replace(
            [
                // /simulacoes/acesso/<código>: o código vem depois de `acesso`.
                "#(/public(?:o)?/simulacoes/acesso/)[^/?\\#\\s\"']+#",
                // `consulta` é um sub-caminho literal de /simulacoes e `{token}` o padrão da rota (nome de transação): não são códigos.
                "#(/public(?:o)?/(?:{$prefixes})/)(?!(?:consulta|acesso)(?:[/?\\#\\s\"']|$)|\\{)[^/?\\#\\s\"']+#",
                "#(/marketing/(?:confirmar|anular-subscricao)/)[^/?\\#\\s\"']+#",
                "#(/redefinir-password/)[^/?\\#\\s\"']+#",
                "#(/verificar-email/)[^/?\\#\\s\"']+/[^/?\\#\\s\"']+#",
                "#((?:^|[?&])(?:{$params})=)[^&\\#\\s\"']*#i",
            ],
            ['$1:token', '$1:token', '$1:token', '$1:token', '$1:id/:hash', '$1[Filtered]'],
            $text
        );
    }

    /** Aplica scrub() a todas as strings de um array. */
    public static function scrubArray(array $values, int $depth = 0): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $values[$key] = self::scrub($value);
            } elseif (is_array($value) && $depth < 8) {
                $values[$key] = self::scrubArray($value, $depth + 1);
            }
        }

        return $values;
    }
}
