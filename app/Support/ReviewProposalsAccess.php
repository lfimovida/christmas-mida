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
        // LF-1503 (André 22/10, ticket TK-3) — o Coordenador Nacional volta a
        // entrar, com a rede toda (o mesmo ramo do Coordenador no
        // controlador, menos a produção pessoal do CEO: ProductionScope).
        // Tinha saído a 24/09 (3d690f25c, LF-100322) e, depois de emitir, era
        // mandado para esta página e levava um 404. Sem «Área Administrativa»,
        // o cartão chega-lhe pela página inicial do Coordenador
        // (Pages/Homepage/NationalCoordinator.jsx).
        'NationalCoordinator',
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
