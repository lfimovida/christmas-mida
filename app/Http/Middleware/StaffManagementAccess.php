<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StaffManagementAccess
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

        // Define roles that have access to staff management
        $allowedRoles = [
            'CEO',
            'OperationsDirector',
            'NationalCoordinator',
            'AdministrativeCoordinator',
            'TeamDirector',
            'JuniorDistrictDirector',
            'FinancialDirector',
            'CreditTeamManager',
        ];

        // Check if user has any of the allowed roles
        $hasAccess = $user->hasAnyRole($allowedRoles);

        if (!$hasAccess) {
            // Redirect unauthorized users to dashboard with error message
            return redirect()->route('dashboard')->with('error', 'Não tem permissão para aceder à gestão de staff.');
        }

        // CreditTeamManager has read-only access to the staff index only
        if ($user->hasRole('CreditTeamManager')) {
            $routeName = $request->route()?->getName();
            if ($routeName !== 'staff' || !$request->isMethod('GET')) {
                return redirect()->route('staff')->with('error', 'Sem permissão para esta operação.');
            }
        }

        return $next($request);
    }
}