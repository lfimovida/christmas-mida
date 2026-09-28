<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ManualManagementAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login');
        }

        // Roles allowed to author/manage the user manual.
        $allowedRoles = [
            'CEO',
            'SuperAdmin',
            'OperationsDirector',
            'MarketingDirector',
        ];

        if (!$user->hasAnyRole($allowedRoles)) {
            return redirect()->route('homepage')->with('error', 'Não tem permissão para gerir o manual.');
        }

        return $next($request);
    }
}
