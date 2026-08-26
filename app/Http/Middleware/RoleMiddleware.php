<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  $role
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $wantsJson = $request->expectsJson() || $request->is('api/*');

        if (!$user) {
            if ($wantsJson) {
                return response()->json([
                    'message' => 'Não autenticado. Por favor, inicie sessão.',
                    'error' => 'Unauthenticated',
                ], 401);
            }

            return redirect()->route('login');
        }

        // Check if user has any of the required roles using Spatie's hasAnyRole method
        if (!$user->hasAnyRole($roles)) {
            if ($wantsJson) {
                return response()->json([
                    'message' => 'Não tem permissão para aceder a este recurso.',
                ], 403);
            }

            // Redirect unauthorized users to homepage with error message
            return redirect()->route('homepage')->with('error', 'Não tem permissão para aceder a esta página.');
        }

        return $next($request);
    }
}




