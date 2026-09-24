<?php

namespace App\Support;

use App\Models\User;

/**
 * Pages the Coordenador Nacional may not open.
 *
 * The role's homepage no longer has the «Área Administrativa», «Área de Marketing»
 * and «Geral» areas; hiding the buttons alone left every page behind their
 * cards one typed URL away. Those pages are refused here (the ones the other
 * roles' guards did not already refuse): Análise, Contratos, Ranking,
 * Documentos, Calendário and Leads. «Rever Propostas» and the post-training
 * follow-up refuse the role in their own role lists instead.
 *
 * ONE list for both ends: the `national-coordinator.blocked` middleware sends
 * the user home from these routes, and HandleInertiaRequests shares the same
 * answer as `routeAccess`, so the cards that point here elsewhere (Ranking in
 * «Área Comercial», Documentos/Calendário in «Área da Academia», the «Leads»
 * shortcut on the dashboards) are not drawn for the role either.
 */
final class NationalCoordinatorBlockedRoutes
{
    public const ROLE = 'NationalCoordinator';

    public static function blocks(?User $user): bool
    {
        return $user !== null && $user->hasRole(self::ROLE);
    }

    public static function allows(?User $user): bool
    {
        return ! self::blocks($user);
    }
}
