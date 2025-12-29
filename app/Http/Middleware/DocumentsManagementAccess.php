<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DocumentsManagementAccess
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

        // Base roles that have access to both documents and vouchers
        $baseRoles = [
            'CEO',
            'SuperAdmin',
            'OperationsDirector',
            'AdministrativeCoordinator',
        ];

        // Check if accessing documents or vouchers route
        $isDocumentsRoute = str_contains($request->path(), 'documentos');
        $isVouchersRoute = str_contains($request->path(), 'vouchers') || str_contains($request->path(), 'vales');

        // Build allowed roles based on route
        $allowedRoles = $baseRoles;

        if ($isDocumentsRoute) {
            // Add MarketingDirector for documents management
            $allowedRoles[] = 'MarketingDirector';
        }

        if ($isVouchersRoute) {
            // Add FinancialDirector for vouchers management
            $allowedRoles[] = 'FinancialDirector';
        }

        // Check if user has any of the allowed roles
        $hasAccess = $user->hasAnyRole($allowedRoles);

        if (!$hasAccess) {
            // Redirect unauthorized users to homepage with error message
            $message = $isDocumentsRoute
                ? 'Não tem permissão para aceder à gestão de documentos.'
                : ($isVouchersRoute
                    ? 'Não tem permissão para aceder à gestão de vouchers.'
                    : 'Não tem permissão para aceder à gestão de documentos e vouchers.');
            return redirect()->route('homepage')->with('error', $message);
        }

        return $next($request);
    }
}
