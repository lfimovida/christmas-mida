<?php

namespace App\Support;

use App\Models\User;

/**
 * Quem entra em «Rever Propostas» (/proposta/revisao, route proposal.review).
 *
 * UMA fonte para as duas pontas: ProposalsController::reviewProposals() recusa
 * com 404 quem aqui dá false, e o cartão «Rever Propostas» da página inicial só
 * é desenhado quando a prop partilhada `routeAccess.reviewProposals` (calculada aqui,
 * em HandleInertiaRequests) é true.
 *
 * LF-100272: o cartão era desenhado sem condição na «Área Administrativa», que
 * também é a página inicial do Diretor de Operações e do SuperAdmin — dois
 * papéis que a rota recusava. Quem clicava levava com um 404. Havia duas listas
 * (a do controlador e nenhuma no ecrã); agora há esta.
 *
 * O papel é o PRIMEIRO (getRoleNames()->first()) de propósito: é o que o
 * controlador usa para escolher o ramo de dados (rede toda, equipa, só o
 * próprio). Uma união de papéis aqui deixaria entrar alguém que o controlador
 * não sabe servir — e o cartão voltaria a mentir. Mudar isto obriga a mudar o
 * controlador ao mesmo tempo.
 */
final class ReviewProposalsAccess
{
    /** Os papéis que reviewProposals() sabe servir (um ramo cada). */
    public const ROLES = [
        'CEO',
        'Coordinator',
        // NationalCoordinator is out: the role has no «Área Administrativa»
        // (where this card lives) and may not open the page by URL either —
        // see NationalCoordinatorBlockedRoutes.
        'FinancialDirector',
        'AdministrativeCoordinator',
        'TeamDirector',
        'JuniorDistrictDirector',
        'CreditTeamManager',
        'Consultant',
        'Trainee',
    ];

    public static function allows(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        // Utilizadores só-crédito (estrutura da Gestora de Crédito) não entram
        // na área de seguros, seja qual for o papel.
        if (! $user->can_access_insurance) {
            return false;
        }

        return in_array($user->getRoleNames()->first(), self::ROLES, true);
    }
}
