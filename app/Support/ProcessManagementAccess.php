<?php

namespace App\Support;

use App\Models\Proposal;
use App\Models\User;
use App\Services\MockModeService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem entra em «Processos de Crédito» (/processos, route processes).
 *
 * LF-100338 — UMA fonte para as duas pontas: ProcessManagementController
 * recusa com 404 quem aqui dá false, e o cartão «Processos de Crédito» da
 * página inicial só é desenhado quando `routeAccess.processes` (calculada aqui,
 * em HandleInertiaRequests) é true. O SuperAdmin via o cartão e levava 404.
 *
 * O papel é o PRIMEIRO de propósito: é o que o controlador usa para escolher o
 * âmbito dos processos (uma só função de papel por utilizador, regra de 24/09).
 */
final class ProcessManagementAccess
{
    public const SEES_EVERY_PROCESS_ROLES = ['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'];
    public const ROLES = [
        'CreditManager',
        'CreditTeamManager',
        'CEO',
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        // LF-100326 — os regionais entram como o Coordenador (decisão do André).
        'NorthCoordinator',
        'SouthCoordinator',
        'AdministrativeCoordinator',
        'OperationsDirector',
        'FinancialDirector',
        // Sempre em modo de demonstração.
        'Trainee',
    ];

    public static function allows(?User $user): bool
    {
        return $user !== null && in_array($user->getRoleNames()->first(), self::ROLES, true);
    }

    /** Scope of the process list/detail; credit team managers use case assignment, not their subtree. */
    public static function proposalsQuery(User $user): Builder
    {
        $role = $user->getRoleNames()->first();
        $base = Proposal::where('business_sector_id', 2);
        if ($role === 'Trainee' && MockModeService::isMockModeEnabled()) {
            return $base->whereRaw('1 = 0');
        }
        if (in_array($role, self::SEES_EVERY_PROCESS_ROLES, true)) {
            return $base;
        }
        if (in_array($role, ['Consultant', 'AdministrativeCoordinator'], true)) {
            return $base->where(fn ($q) => $q->where('creator_id', $user->id)->orWhere('assigned_id', $user->id));
        }
        if ($role === 'CreditTeamManager') {
            return $base->where(fn ($q) => $q->where('credit_manager_id', $user->id)->orWhere('creator_id', $user->id)->orWhere('assigned_id', $user->id));
        }
        $ids = RegionalCoordinators::teamMembers($user)->pluck('id')->push($user->id)->all();
        return $base->where(fn ($q) => $q->whereIn('creator_id', $ids)->orWhereIn('assigned_id', $ids));
    }

    /** Internal status alone never grants another process's documents. Consultant uploads are separate. */
    public static function canViewDocuments(User $user, Proposal $proposal): bool
    {
        $role = $user->getRoleNames()->first();
        if (in_array($role, ['CreditManager', 'CEO'], true)) {
            return true;
        }
        if ($role === 'CreditTeamManager' && self::proposalAssignedToGc($proposal, $user)) {
            return true;
        }
        if ($role === 'Consultant') {
            return false;
        }
        return (bool) $user->is_interno && self::proposalsQuery($user)->whereKey($proposal->id)->exists();
    }

    public static function hidesDocumentPanels(User $user): bool
    {
        return in_array($user->getRoleNames()->first(), ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'], true);
    }

    public static function offersDocumentReview(User $user): bool
    {
        $role = $user->getRoleNames()->first();

        return self::allows($user) && !self::hidesDocumentPanels($user)
            && !in_array($role, ['Consultant', 'Trainee'], true)
            && (in_array($role, ['CreditManager', 'CreditTeamManager', 'CEO'], true) || $user->is_interno);
    }

    public static function proposalAssignedToGc(Proposal $proposal, User $user): bool
    {
        return (int) $proposal->credit_manager_id === (int) $user->id
            || (int) $proposal->creator_id === (int) $user->id
            || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $user->id);
    }
}
