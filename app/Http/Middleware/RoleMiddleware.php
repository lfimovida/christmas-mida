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
    public function handle(Request $request, Closure $next, string $role): Response
    {
        $user = $request->user();
        
        if (!$user) {
            return redirect()->route('login');
        }

        // Handle comma-separated roles (check if user has ANY of the roles)
        $roles = array_map('trim', explode(',', $role));
        
        // Check if user has any of the required roles using Spatie's hasAnyRole method
        if (!$user->hasAnyRole($roles)) {
            // Redirect unauthorized users to homepage with error message
            return redirect()->route('homepage')->with('error', 'Não tem permissão para aceder a esta página.');
        }

        return $next($request);
    }
}




