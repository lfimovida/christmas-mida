<?php

namespace App\Support;

use App\Models\User;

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
}
