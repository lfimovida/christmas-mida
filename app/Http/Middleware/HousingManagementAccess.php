<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HousingManagementAccess
{
    /**
     * Quem entra na gestão do imobiliário (Casas, Definições, Estatísticas).
     *
     * LF-100338 — é também o que desenha os três cartões do imobiliário na
     * página inicial (routeAccess.houses / realEstateSettings /
     * realEstateAnalytics): o Coordenador e o Coordenador Nacional viam-nos e
     * eram mandados de volta para a página inicial.
     */
    public const ROLES = [
        'RealEstateManager',
        'RealEstateAgent',
        'CEO',
        'SuperAdmin',
        'AdministrativeCoordinator',
        'MarketingDirector',
        'OperationsDirector',
    ];

    public static function allows(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ROLES);
    }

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

        if (! self::allows($user)) {
            // Redirect unauthorized users to homepage with error message
            return redirect()->route('homepage')->with('error', 'Não tem permissão para aceder à gestão de imobiliário.');
        }

        return $next($request);
    }
}
