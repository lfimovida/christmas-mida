<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StaffManagementAccess
{
    /** Quem entra na gestão de staff (/equipa). Também lido pelo mapa da Mida. */
    public const ROLES = [
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'AdministrativeCoordinator',
        'TeamDirector',
        'JuniorDistrictDirector',
        'FinancialDirector',
        'CreditTeamManager',
    ];

    /**
     * LF-100308 — quem pode REGISTAR utilizadores (GET /equipa/criar e o POST).
     *
     * É a única lista: a rota recusa (403) quem não está aqui, e o cartão
     * «Registos Internos» e o botão «Criar user» são desenhados a partir do
     * prop partilhado `canRegisterStaff`, que chama canRegister(). O DE e o
     * DDJ ficaram de fora: continuam a ver a sua equipa e a gerir os cargos
     * dos seus subordinados, mas quem entra na rede entra pelo recrutamento
     * (candidato → Academia, LF-1398), não por um registo interno.
     */
    public const REGISTER_ROLES = [
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'AdministrativeCoordinator',
        'FinancialDirector',
    ];

    /**
     * LF-1493 — a regra da ficha numa só função: papel de gestão, sem Gestor de
     * Crédito (só vê a listagem, mesmo acumulando outro cargo) e, para DE/DDJ,
     * só quem é da sua equipa. SuperAdmin sem papel de gestão não entra.
     */
    public static function canOpenRecord(User $viewer, User $target): bool
    {
        return self::canOpenRecords($viewer)
            && (! app(\App\Http\Controllers\StaffController::class)->isTeamRestricted($viewer)
                || $viewer->getTeamMembers()->contains('id', $target->id));
    }

    /** A parte da porta que não depende do alvo (papel + exclusão do Gestor de Crédito). */
    public static function canOpenRecords(User $viewer): bool
    {
        return $viewer->hasAnyRole(self::ROLES) && ! $viewer->hasRole('CreditTeamManager');
    }

    private const REGISTER_ROUTES = ['staff.create', 'staff.store'];

    /** União de papéis (hasAnyRole): um segundo papel nunca tira o acesso. */
    public static function canRegister(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::REGISTER_ROLES);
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

        // Check if user has any of the allowed roles
        $hasAccess = $user->hasAnyRole(self::ROLES);

        if (!$hasAccess) {
            // Redirect unauthorized users to dashboard with error message
            return redirect()->route('dashboard')->with('error', 'Não tem permissão para aceder à gestão de staff.');
        }

        // LF-100308 — o formulário de criação e a criação em si: só REGISTER_ROLES.
        if (in_array($request->route()?->getName(), self::REGISTER_ROUTES, true) && !self::canRegister($user)) {
            abort(403, 'Não tem permissão para registar utilizadores.');
        }

        // CreditTeamManager has read-only access to the staff index only
        if (! self::canOpenRecords($user)) {
            $routeName = $request->route()?->getName();
            if ($routeName !== 'staff' || !$request->isMethod('GET')) {
                return redirect()->route('staff')->with('error', 'Sem permissão para esta operação.');
            }
        }

        return $next($request);
    }
}