<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100648 — uma sessão só vale para a password com que foi aberta.
 *
 * Mudar ou repor a password apaga as sessões guardadas e roda o
 * remember_token (User::endAllSessions), mas isso são dois passos e há
 * pedidos em curso: um cookie «lembrar-me» antigo que chegue entre os dois
 * abre uma sessão nova, e um pedido de uma sessão antiga que acabe depois do
 * apagar volta a escrever a linha dele. Nenhuma ordem dos passos fecha isto
 * por si.
 *
 * A regra que não depende da ordem é a do AuthenticateSession do Laravel:
 * cada sessão guarda o hash da password do utilizador (password_hash_<guard>.<id>)
 * e cada pedido compara-o com o da BD; um login pelo cookie «lembrar-me» só
 * vale se o hash que o cookie traz (id|token|hash) for o atual. Mudou a
 * password, todas as sessões abertas antes (ou pelo cookie antigo) deixam de
 * valer no pedido seguinte, onde quer que tenham nascido. Quem mudou a
 * password continua: no fim do pedido dele a sessão fica com o hash novo.
 *
 * A classe do Laravel não serve tal como está: lança AuthenticationException
 * em qualquer rota (um simulador público mandaria para o login). Aqui a
 * recusa é a do EnsureUserIsActive: rota com `auth` vai para o login, rota
 * pública segue como visitante. Sai com logoutCurrentDevice(), que não roda
 * o remember_token: Auth::logout() invalidaria o cookie «lembrar-me» que
 * quem mudou a password acabou de receber.
 */
class EndSessionOnPasswordChange
{
    public const MESSAGE = 'A password desta conta foi alterada. Inicie sessão novamente.';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard();
        if (! $guard instanceof SessionGuard || ! $request->hasSession()) {
            return $next($request);
        }

        $user = $guard->user();
        $hash = $user?->getAuthPassword();
        if (! is_string($hash) || $hash === '') {
            return $next($request);
        }

        $stored = $request->session()->get(self::key($user->getAuthIdentifier()));
        $stale = is_string($stored) && ! hash_equals($stored, $hash);

        // O cookie que fez este login (o guard só o aceita para o id que ele
        // traz; um cookie de outra pessoa não autenticou este utilizador).
        $cookie = $request->cookies->get($guard->getRecallerName());
        if ($guard->viaRemember() && is_string($cookie)
            && (string) (new Recaller($cookie))->id() === (string) $user->getAuthIdentifier()) {
            $cookieHash = explode('|', $cookie)[2] ?? '';
            $stale = $stale || $cookieHash === '' || ! hash_equals($hash, $cookieHash);
        }

        if ($stale) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if (! EnsureUserIsActive::routeRequiresAuth($request) && ! $request->routeIs('login')) {
                return $next($request);
            }

            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => self::MESSAGE], 401);
            }

            return redirect()
                ->route('login')
                ->setStatusCode($request->isMethod('GET') ? 302 : 303)
                ->withErrors(['email' => self::MESSAGE]);
        }

        $request->session()->put(self::key($user->getAuthIdentifier()), $hash);

        $response = $next($request);

        // Depois do pedido: quem acabou de mudar a password fica com o hash
        // novo (o modelo em memória é o mesmo que o controlador atualizou), e
        // quem acabou de entrar fica com o seu.
        if (($after = $guard->user()) !== null) {
            $request->session()->put(self::key($after->getAuthIdentifier()), $after->getAuthPassword());
        }

        return $response;
    }

    /**
     * O hash guarda-se por utilizador: a sessão que passa a ser de outra
     * pessoa (um login novo, ou actingAs nos testes) não compara o hash de
     * uma com a password da outra. O que esta regra apanha é a MESMA pessoa
     * com uma password diferente da que tinha quando a sessão a viu.
     */
    private static function key(mixed $userId): string
    {
        return 'password_hash_'.Auth::getDefaultDriver().'.'.$userId;
    }
}
