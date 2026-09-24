<?php

namespace App\Support;

use App\Models\User;

/**
 * Quem entra na gestão de imobiliário (/admin/imoveis e /admin/imobiliario:
 * Casas, Configurações e Estatísticas do Imobiliário).
 *
 * UMA fonte para as duas pontas (LF-100326): o middleware
 * App\Http\Middleware\HousingManagementAccess recusa quem aqui dá false, e os
 * cartões do Imobiliário da página inicial do Gestor(a) de Imobiliário só são
 * desenhados quando a prop partilhada `routeAccess.housingManagement`
 * (calculada aqui, em HandleInertiaRequests) é true.
 *
 * A regra é a que o middleware já aplicava — qualquer um destes papéis
 * (hasAnyRole) —, só mudou de sítio.
 */
final class HousingManagementAccess
{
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
}
