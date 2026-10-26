<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * LF-100558 — as páginas de quem tem sessão não ficam guardadas no browser.
 *
 * Sem cabeçalho de cache o Laravel envia `no-cache, private`, e o `no-cache`
 * não impede o browser de GUARDAR a página: o botão Voltar (e a bfcache)
 * mostra-a de novo sem perguntar ao servidor, já depois de a pessoa ter
 * terminado a sessão — os passos da emissão trazem NIF, CC e respostas de
 * saúde nos props. `no-store` é a única directiva que proíbe a cópia.
 *
 * Só se mexe nas respostas que SÃO a página: HTML e as respostas Inertia
 * (JSON com `X-Inertia`, os mesmos props). Ficheiros (download, PDF, imagens,
 * stream) e JSON de API ficam como os controladores os deixaram — vários já
 * mandam o seu próprio `no-store`, e um download não deve mudar de forma.
 * Quem não tem sessão (páginas públicas, login) fica como estava.
 */
class NoStoreForAuthenticatedPages
{
    public const CACHE_CONTROL = 'no-store, private';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->user() === null || ! $this->isPage($response)) {
            return $response;
        }

        $response->headers->set('Cache-Control', self::CACHE_CONTROL);

        return $response;
    }

    private function isPage(Response $response): bool
    {
        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return false;
        }

        if (str_starts_with(strtolower((string) $response->headers->get('Content-Disposition')), 'attachment')) {
            return false;
        }

        if ($response->headers->has('X-Inertia')) {
            return true;
        }

        // Uma view (a página Inertia inicial incluída) ainda não tem
        // Content-Type aqui: o Symfony só põe o `text/html` por omissão no
        // prepare(), ao enviar. Sem tipo é HTML; com tipo, só o HTML.
        $type = strtolower((string) $response->headers->get('Content-Type'));

        return $type === '' || str_starts_with($type, 'text/html');
    }
}
