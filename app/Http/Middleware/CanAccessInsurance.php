<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Walls credit-only users off from the insurance (seguros) side of the platform.
 *
 * `users.can_access_insurance` defaults to TRUE, so every pre-existing user keeps
 * exactly the access they had before the column existed — this only blocks accounts
 * explicitly flagged credit-only (e.g. the Gestor(a) de Crédito structure absorbed
 * from the partner company). We 404 rather than 403 so the insurance area is simply
 * invisible to them, matching how the homepage cards are hidden.
 *
 * NOTE: only apply this to genuinely insurance-specific routes. Funding/credit
 * routes (financiamentos, processos) and shared routes (documents, calendar) must
 * stay open to credit-only users.
 */
class CanAccessInsurance
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login');
        }

        if (!$user->can_access_insurance) {
            abort(404);
        }

        return $next($request);
    }
}
