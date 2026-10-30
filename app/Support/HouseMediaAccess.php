<?php

namespace App\Support;

use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem vê as fotografias (e os dados de anúncio) de um imóvel — LF-1421.
 *
 * A regra era privada do HouseImageController; o Estúdio de Marketing
 * (LF-1558) faz a mesma pergunta antes de pôr uma casa e a sua fotografia de
 * capa num pedido de imagem, por isso passou para aqui. Uma regra, dois
 * leitores:
 *
 *  - anunciado (House::isPubliclyAdvertised) → toda a gente;
 *  - não anunciado → quem gere o parque de imóveis, o agente a quem a casa está
 *    atribuída, ou quem vê um processo dessa casa (RealEstateProcess::visibleTo).
 *
 * visibleHouses() é a mesma regra em SQL, para a lista do seletor do Estúdio.
 */
final class HouseMediaAccess
{
    /**
     * Papéis que gerem o parque de imóveis todo (HousingManagementAccess menos
     * o RealEstateAgent, que só chega às casas dele — pelo `agent_id` ou pelo
     * processo, como qualquer consultor).
     */
    public const HOUSING_ROLES = [
        'RealEstateManager', 'CEO', 'SuperAdmin',
        'AdministrativeCoordinator', 'MarketingDirector', 'OperationsDirector',
    ];

    public static function mayView(?User $user, House $house): bool
    {
        if ($house->isPubliclyAdvertised()) {
            return true;
        }

        if (! $user) {
            return false;
        }

        if ($user->hasAnyRole(self::HOUSING_ROLES)) {
            return true;
        }

        // O agente a quem o imóvel está atribuído na Gestão de Imóveis.
        if ((int) $house->agent_id === (int) $user->id) {
            return true;
        }

        return RealEstateProcess::query()
            ->visibleTo($user)
            ->where('house_id', $house->id)
            ->exists();
    }

    /** As casas que mayView() deixa ver a este utilizador, em SQL. */
    public static function visibleHouses(User $user): Builder
    {
        $query = House::query();

        if ($user->hasAnyRole(self::HOUSING_ROLES)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where(fn (Builder $p) => $p->publiclyAdvertised())
                ->orWhere('agent_id', $user->id)
                ->orWhereIn('id', RealEstateProcess::query()->visibleTo($user)->whereNotNull('house_id')->select('house_id'));
        });
    }
}
