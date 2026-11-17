<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * LF-100874 — onde as tags de marketing (Google Ads + Meta Pixel) podem correr.
 *
 * As páginas públicas do cliente abrem por um link com token: /publico/docs,
 * /publico/escolha, /publico/rgpd, /publico/cpcv-imobiliario, … O token é a
 * única credencial dessas páginas (o /publico/docs serve o Cartão de Cidadão
 * de todos os titulares), e o gtag('config') e o fbq('track','PageView') mandam
 * o URL inteiro da página à Google e à Meta. Por isso essas páginas não
 * recebem os IDs: sem IDs o tracking.js não tem o que carregar, aceite ou não
 * o banner.
 *
 * Regra (de propósito larga, nada a ganhar nestas páginas):
 *  - nenhuma rota com um parâmetro {token} (inclui /marketing/confirmar/{token});
 *  - nada debaixo de /publico/, excepto os simuladores públicos (/publico/simular/…),
 *    que são a origem das conversões.
 * O tracking.js aplica a mesma regra do lado do browser (segunda rede).
 */
class MarketingTagsScope
{
    /** O único prefixo de /publico/ onde as tags podem correr. */
    public const PUBLIC_ALLOWED_PREFIX = 'publico/simular';

    public static function allowsTagsOn(Request $request): bool
    {
        $route = $request->route();
        if ($route !== null && in_array('token', $route->parameterNames(), true)) {
            return false;
        }

        return self::allowsTagsOnPath($request->path());
    }

    /** A parte da regra que só depende do caminho (sem a barra inicial). */
    public static function allowsTagsOnPath(string $path): bool
    {
        $path = trim($path, '/');

        if ($path === 'publico' || str_starts_with($path, 'publico/')) {
            return $path === self::PUBLIC_ALLOWED_PREFIX
                || str_starts_with($path, self::PUBLIC_ALLOWED_PREFIX . '/');
        }

        return true;
    }
}
