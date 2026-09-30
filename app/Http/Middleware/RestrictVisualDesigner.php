<?php

namespace App\Http\Middleware;

use App\Support\VisualDesignerAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1437 — o «3D Designer» só chega às rotas de VisualDesignerAccess; tudo o
 * resto dá 403, antes do model binding (prioridade em bootstrap/app.php) e
 * antes do controlador. Os outros papéis passam sem alteração.
 */
class RestrictVisualDesigner
{
    public const MESSAGE = 'O seu cargo só dá acesso à página inicial, ao perfil, ao manual e à Mida.';

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! VisualDesignerAccess::restricts(Auth::user())
            || ($route && VisualDesignerAccess::allowsRoute($route, $request->method()))) {
            return $next($request);
        }

        // X-Refusal-Reason: a frase chega ao ecrã (bootstrap/app.php) e distingue
        // esta recusa de um 403 do próprio controlador.
        abort(403, self::MESSAGE, ['X-Refusal-Reason' => '1']);
    }
}
