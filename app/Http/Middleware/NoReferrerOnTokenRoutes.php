<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100876 — as páginas públicas abertas por um link com token não mandam o
 * URL (com o token, a única credencial da página) como Referer a ninguém.
 *
 * O <meta name="referrer"> do LF-100874 cobre o HTML; este cabeçalho cobre
 * também os redirecionamentos e os ficheiros que essas páginas servem
 * (PDF, imagens do Cartão de Cidadão), onde não há <meta>.
 */
class NoReferrerOnTokenRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->route()?->parameter('token') !== null) {
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }

        return $response;
    }
}
