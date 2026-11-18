<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100876 — as páginas públicas abertas por um link com token não mandam o
 * URL (com o token, a única credencial da página) como Referer a ninguém.
 *
 * O <meta name="referrer"> do LF-100874 cobre o HTML; este cabeçalho cobre
 * também os redirecionamentos e os ficheiros que essas páginas servem
 * (PDF, imagens do Cartão de Cidadão), onde não há <meta>.
 *
 * LF-101053 — without a Referer, `back()` after a write on these pages fell back
 * to the session's last full-page GET: the PDF opened with «Ver» (the Inertia
 * request then looped on it) or another client link open in the same browser.
 * A write that arrives with no Referer is answered as if it came from its own
 * link page, so every `back()` (controllers, validation, rate limiters) returns
 * there. Nothing leaves the server: the browser still sends no Referer.
 */
class NoReferrerOnTokenRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $token = $route instanceof Route ? $route->parameter('token') : null;

        if ($token !== null && ! $request->isMethodSafe() && blank($request->headers->get('referer'))
            && ($page = $this->linkPage($route, (string) $token)) !== null) {
            $request->headers->set('referer', $page);
        }

        $response = $next($request);

        if ($token !== null) {
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }

        return $response;
    }

    /**
     * The link's own page: the route's URI cut right after `{token}`
     * (`publico/docs/{token}/upload` → `/publico/docs/<token>`), only when a GET
     * route with exactly that URI exists. Compared by URI pattern, so nothing is
     * matched or bound on the shared route objects.
     */
    public static function linkPageUri(Route $route): ?string
    {
        $uri = $route->uri();
        $cut = strpos($uri, '{token}');
        if ($cut === false) {
            return null;
        }

        $page = substr($uri, 0, $cut + strlen('{token}'));
        $gets = app('router')->getRoutes()->getRoutesByMethod()['GET'] ?? [];

        return isset($gets[$page]) ? $page : null;
    }

    private function linkPage(Route $route, string $token): ?string
    {
        $page = self::linkPageUri($route);

        return $page === null ? null : url(str_replace('{token}', rawurlencode($token), $page));
    }
}
