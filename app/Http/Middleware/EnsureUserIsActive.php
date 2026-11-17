<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100349 — um utilizador com o papel Inactive (arquivado) nunca passa de
 * nenhum pedido `web` nem `api`, venha a autenticação de onde vier:
 *
 *  - sessão aberta antes do arquivo: o login recusa Inactive
 *    (LoginRequest), mas uma sessão já aberta nunca volta ao login;
 *  - cookie «lembrar-me»: Auth::user() reconstrói o utilizador a partir do
 *    cookie sem passar pelo LoginRequest. Como este middleware chama
 *    Auth::user(), o login automático acontece AQUI e é recusado aqui.
 *
 * Termina a sessão (Auth::logout() também roda o remember_token) e
 * invalida-a. Depois:
 *  - rota que exige `auth` (e a própria página de login): vai para o login
 *    com a mesma frase que o login mostra; pedidos JSON (não Inertia)
 *    recebem 403 com a mesma frase;
 *  - rota pública (simuladores, microsite, links RGPD por token, webhooks):
 *    segue como visitante. Um ex-colaborador com um cookie antigo que abre
 *    um simulador vê o simulador, não o login.
 */
class EnsureUserIsActive
{
    public const INACTIVE_ROLE = 'Inactive';

    /** A frase do login (LoginRequest::authenticate). */
    public const MESSAGE = 'O seu user está inativo, contate o suporte';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! self::isInactive($user)) {
            return $next($request);
        }

        Auth::logout();
        // O grupo `api` só tem sessão quando o pedido vem do frontend
        // (Sanctum stateful; LF-100657 tirou o EnsureApiSession).
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if (! self::routeRequiresAuth($request) && ! $request->routeIs('login')) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        // 303 fora de GET: um PUT/PATCH/DELETE do Inertia seguiria um 302 com
        // o mesmo método (o middleware do Inertia, que faria a conversão,
        // corre depois deste).
        $redirect = redirect()
            ->route('login')
            ->setStatusCode($request->isMethod('GET') ? 302 : 303);

        return $request->hasSession()
            ? $redirect->withErrors(['email' => self::MESSAGE])
            : $redirect;
    }

    /**
     * A regra da plataforma para «arquivado»: a que este middleware aplica a
     * cada pedido. Pública para que o trabalho que corre fora de um pedido em
     * nome de alguém (os resumos de email por lotes, #787) use esta mesma.
     */
    public static function isInactive(?\App\Models\User $user): bool
    {
        return $user !== null && $user->hasRole(self::INACTIVE_ROLE);
    }

    /**
     * A rota tem `auth`/`auth:<guard>` (por alias ou pela classe). Pública
     * para o EndSessionOnPasswordChange (LF-100648), que recusa da mesma forma.
     */
    public static function routeRequiresAuth(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if ($middleware === 'auth' || str_starts_with($middleware, 'auth:')
                || $middleware === Authenticate::class || str_starts_with($middleware, Authenticate::class.':')) {
                return true;
            }
        }

        return false;
    }
}
