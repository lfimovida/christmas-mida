<?php

namespace App\Support;

use App\Models\User;

/**
 * LF-100195 — quem lê o organograma (/organograma, route organograma.index).
 *
 * Decisão do André (20/10/2026): só os papéis que gerem a equipa leem o
 * organograma, em vez de qualquer utilizador autenticado. A lista sai do que a
 * plataforma OFERECE a cada papel (regra de 21/09), e havia duas ofertas:
 *
 *   - o cartão «Organograma» da página inicial, desenhado sem condição nas
 *     páginas do CEO (e do SuperAdmin, que recebe a do CEO), do Diretor de
 *     Operações, dos Coordenadores (o Nacional incluído, e o Norte/Sul), do
 *     DE, do DDJ e da Diretora de Marketing;
 *   - a gestão da equipa (/equipa, StaffManagementAccess::ROLES).
 *
 * Fica a interseção, a regra mais estreita em que as duas concordam: quem gere
 * a equipa E já tinha o cartão. O Coordenador, os regionais, a Diretora de
 * Marketing e o SuperAdmin tinham o cartão mas não gerem a equipa (/equipa
 * recusa-os); a Coordenadora Administrativa, a Diretora Financeira e a Gestora
 * de Crédito gerem a equipa mas nunca tiveram o cartão.
 *
 * UMA fonte para as duas pontas, como em ProcessManagementAccess: o
 * OrganogramaController recusa com 404 quem aqui dá false, o cartão só é
 * desenhado quando `routeAccess.organograma` (calculada aqui, em
 * HandleInertiaRequests) é true, e o mapa da Mida (MidaSystemPrompt) só lista
 * /organograma a quem aqui dá true.
 *
 * O âmbito do que cada um vê (a própria estrutura ou a rede inteira) continua
 * a ser da VisibilityScope; esta classe só decide se entra.
 */
final class OrganogramaAccess
{
    public const ROLES = [
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'TeamDirector',
        'JuniorDistrictDirector',
    ];

    /** União de papéis (hasAnyRole), como StaffManagementAccess. */
    public static function allows(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ROLES);
    }
}
