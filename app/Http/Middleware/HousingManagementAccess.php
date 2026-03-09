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

        // Define roles that have access to housing management
        $allowedRoles = [
            'RealEstateManager',
            'RealEstateAgent',
            'CEO',
            'SuperAdmin',
            'AdministrativeCoordinator',
            'MarketingDirector',
            'OperationsDirector',
        ];

        // Check if user has any of the allowed roles
        $hasAccess = $user->hasAnyRole($allowedRoles);

        if (!$hasAccess) {
            // Redirect unauthorized users to homepage with error message
            return redirect()->route('homepage')->with('error', 'Não tem permissão para aceder à gestão de imobiliário.');
        }

        return $next($request);
    }
}
