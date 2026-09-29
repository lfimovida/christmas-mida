<?php

namespace App\Http\Middleware;

use App\Support\NationalCoordinatorBlockedRoutes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends the Coordenador Nacional home from pages the role no longer has on the
 * homepage — see NationalCoordinatorBlockedRoutes.
 */
class BlockNationalCoordinator
{
    public function handle(Request $request, Closure $next): Response
    {
        if (NationalCoordinatorBlockedRoutes::blocks($request->user())) {
            return redirect()->route('homepage');
        }

        return $next($request);
    }
}
