<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HousingManagementAccess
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

        // A lista de papéis vive em App\Support\HousingManagementAccess: é a
        // mesma que decide se os cartões do Imobiliário são desenhados na
        // página inicial (LF-100326).
        $hasAccess = \App\Support\HousingManagementAccess::allows($user);

        if (!$hasAccess) {
            // Redirect unauthorized users to homepage with error message
            return redirect()->route('homepage')->with('error', 'Não tem permissão para aceder à gestão de imobiliário.');
        }

        return $next($request);
    }
}
