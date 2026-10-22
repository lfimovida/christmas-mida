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
 * Estende StartSession para a lista de prioridade do Laravel o manter na
 * posição certa (antes de qualquer middleware que autentique). Aplicar só a
 * rotas concretas, nunca ao grupo web.
 */
class StartSessionIfCookie extends StartSession
{
    public function handle($request, Closure $next)
    {
        if (! $this->hasSessionCookie($request)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

    private function hasSessionCookie(Request $request): bool
    {
        // Depois do EncryptCookies: um cookie que não desencripta já não está aqui.
        return $request->cookies->has(config('session.cookie'));
    }
}
