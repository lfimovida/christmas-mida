<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100349 — um utilizador com o papel Inactive (arquivado) nunca passa de
 * nenhum pedido `web`, venha a autenticação de onde vier:
 *
 *  - sessão aberta antes do arquivo: o login recusa Inactive
 *    (LoginRequest), mas uma sessão já aberta nunca volta ao login;
 *  - cookie «lembrar-me»: Auth::user() reconstrói o utilizador a partir do
 *    cookie sem passar pelo LoginRequest. Como este middleware chama
 *    Auth::user(), o login automático acontece AQUI e é recusado aqui.
 *
 * Termina a sessão (Auth::logout() também roda o remember_token), invalida-a
 * e manda para o login com a mesma frase que o login mostra. Pedidos JSON
 * (não Inertia) recebem 403 com a mesma frase.
 */
class EnsureUserIsActive
{
    public const INACTIVE_ROLE = 'Inactive';

    /** A frase do login (LoginRequest::authenticate). */
    public const MESSAGE = 'O seu user está inativo, contate o suporte';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user || ! $user->hasRole(self::INACTIVE_ROLE)) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        // 303 fora de GET: um PUT/PATCH/DELETE do Inertia seguiria um 302 com
        // o mesmo método (o middleware do Inertia, que faria a conversão,
        // corre depois deste).
        return redirect()
            ->route('login')
            ->setStatusCode($request->isMethod('GET') ? 302 : 303)
            ->withErrors(['email' => self::MESSAGE]);
    }
}
