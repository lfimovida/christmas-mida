<?php

namespace App\Support;

use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;

/**
 * Quem vê os ficheiros de anúncio de um imóvel (fotografias, LF-1421, e
 * visitas virtuais, LF-1554) — uma regra só, tirada do HouseImageController
 * para as visitas não terem uma segunda cópia que pudesse divergir.
 *
 * Anunciado → toda a gente. Não anunciado → só quem gere imóveis, o agente
 * da casa, ou quem tem acesso ao processo daquele imóvel.
 */
final class HouseMediaAccess
{
    /**
     * Papéis que gerem o parque de imóveis todo (HousingManagementAccess menos
     * o RealEstateAgent, que nessa área só trata dos imóveis dele — aqui chega
     * pelo `agent_id` ou pelo processo, como qualquer consultor).
     */
    public const HOUSING_ROLES = [
        'RealEstateManager', 'CEO', 'SuperAdmin',
        'AdministrativeCoordinator', 'MarketingDirector', 'OperationsDirector',
    ];

    public static function mayView(House $house, ?User $user): bool
    {
        return $house->isPubliclyAdvertised() || self::isStaffViewer($house, $user);
    }

    /**
     * Vê o imóvel por dentro da plataforma, anunciado ou não — o que também
     * deixa ver uma visita ainda oculta, para a poder rever antes de publicar.
     */
    public static function isStaffViewer(House $house, ?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->hasAnyRole(self::HOUSING_ROLES)) {
            return true;
        }

        // O agente a quem o imóvel está atribuído na Gestão de Imóveis.
        if ($house->agent_id !== null && (int) $house->agent_id === (int) $user->id) {
            return true;
        }

        return RealEstateProcess::query()
            ->visibleTo($user)
            ->where('house_id', $house->id)
            ->exists();
    }

    /**
     * LF-1558 — as casas que mayView() deixa ver a este utilizador, em SQL
     * (o seletor de casas do Estúdio de Marketing).
     */
    public static function visibleHouses(User $user): \Illuminate\Database\Eloquent\Builder
    {
        $query = House::query();

        if ($user->hasAnyRole(self::HOUSING_ROLES)) {
            return $query;
        }

        return $query->where(function (\Illuminate\Database\Eloquent\Builder $q) use ($user) {
            $q->where(fn (\Illuminate\Database\Eloquent\Builder $p) => $p->publiclyAdvertised())
                ->orWhere('agent_id', $user->id)
                ->orWhereIn('id', RealEstateProcess::query()->visibleTo($user)->whereNotNull('house_id')->select('house_id'));
        });
    }
}
