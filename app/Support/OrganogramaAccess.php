<?php

namespace App\Support;

use App\Models\User;

/**
 * LF-100195 — quem lê o organograma (/organograma, route organograma.index).
 *
 * Decisão do André (20/10/2026): a leitura deixa de estar aberta a qualquer
 * utilizador autenticado. A lista final é do André (21/10, respostas às
 * perguntas do PR #654) e tem duas partes:
 *
 *   - STAFF_ROLES: quem gere a equipa — os papéis a quem a plataforma já
 *     oferecia o cartão «Organograma» (CEO, SuperAdmin, Diretor de Operações,
 *     Coordenador, Coordenador Nacional, Coordenadores Norte/Sul, DE, DDJ,
 *     Diretora de Marketing) mais a Coordenadora Administrativa e a Diretora
 *     Financeira, que já mudavam o superior de alguém (EDIT_ROLES);
 *   - os papéis que a definição «âmbito de visibilidade por cargo» governa
 *     (VisibilityScope::ROLES): «se há uma definição, segue-se a definição».
 *     Leem, com o âmbito que a definição lhes dá. Um papel acrescentado à
 *     definição fica coberto sem tocar aqui.
 *
 * Ficam de fora a Academia, o Crédito e o Imobiliário (e o 3D Designer e o
 * Inativo, pelas guardas globais).
 *
 * UMA fonte para todas as pontas, como em ProcessManagementAccess: o
 * OrganogramaController recusa com 404 quem aqui dá false; o cartão só é
 * desenhado quando `routeAccess.organograma` (calculada aqui, em
 * HandleInertiaRequests) é true; o mapa da Mida (MidaSystemPrompt) só lista
 * /organograma a quem aqui dá true; e o artigo «Organograma» do manual (que
 * /manual e a pesquisa da Mida filtram por papel) recebe roles() no
 * ManualArticlesSeeder.
 *
 * O âmbito do que cada um vê (a própria estrutura ou a rede inteira) continua
 * a ser da VisibilityScope; esta classe só decide se entra.
 */
final class OrganogramaAccess
{
    /** Quem gere a equipa (André, 21/10). */
    public const STAFF_ROLES = [
        'CEO',
        'SuperAdmin',
        'OperationsDirector',
        'NationalCoordinator',
        'Coordinator',
        'NorthCoordinator',
        'SouthCoordinator',
        'AdministrativeCoordinator',
        'FinancialDirector',
        'MarketingDirector',
        'TeamDirector',
        'JuniorDistrictDirector',
    ];

    /** @return list<string> STAFF_ROLES ∪ os papéis da definição de âmbito. */
    public static function roles(): array
    {
        return array_values(array_unique([...self::STAFF_ROLES, ...array_keys(VisibilityScope::ROLES)]));
    }

    /** União de papéis (hasAnyRole), como StaffManagementAccess. */
    public static function allows(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::roles());
    }
}
