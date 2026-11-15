<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/**
 * LF-100289 — só arranca a sessão quando o pedido já traz o cookie de sessão.
 *
 * Quem não traz cookie não pode estar autenticado pela sessão, por isso numa
 * rota que decide por «anunciado → toda a gente; senão, quem tem o processo»
 * (as fotografias de imóveis) o visitante anónimo recebe exatamente o mesmo
 * resultado sem que se crie uma sessão (um INSERT com SESSION_DRIVER=database)
 * por imagem. Falha fechado: sem sessão, Auth::user() é null e o que não está
 * anunciado dá 404.
 *
 * COMPÕE o StartSession em vez de o estender: a rota tira o StartSession do
 * grupo web com withoutMiddleware(), e o Router::resolveMiddleware() exclui
 * também as SUBCLASSES da classe excluída (isSubclassOf) — uma subclasse nunca
 * corria, e o dono com sessão recebia 404 nas fotografias por anunciar
 * (revisão do PR #690). A posição na cadeia (antes de quem lê a sessão e do
 * model binding) vem da lista de prioridade, em bootstrap/app.php.
 * Aplicar só a rotas concretas, nunca ao grupo web.
 */
class StartSessionIfCookie
{
    public function __construct(private StartSession $startSession)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        if (! $this->hasSessionCookie($request)) {
            return $next($request);
        }

        return $this->startSession->handle($request, $next);
    }

    private function hasSessionCookie(Request $request): bool
    {
        // Depois do EncryptCookies: um cookie que não desencripta já não está aqui.
        return $request->cookies->has(config('session.cookie'));
    }
}
