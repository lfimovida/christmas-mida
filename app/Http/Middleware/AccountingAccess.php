<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1656 — guarda das rotas da «Contabilidade». A regra vive em
 * App\Support\AccountingAccess (a mesma que decide o cartão da página inicial).
 */
class AccountingAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(\App\Support\AccountingAccess::allows($request->user()), 404);

        return $next($request);
    }
}
