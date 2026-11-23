<?php

namespace App\Support;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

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

    /**
     * LF-1710 — os papéis a quem reviewProposals() mostra a empresa inteira
     * sem recorte comercial: a direção e o apoio administrativo. O Coordenador
     * e o Coordenador Nacional também leem a rede toda, mas pela via comercial
     * (ProductionScope), e a linha «propostas paradas na seguradora» do motor
     * «Precisa de ti» é de quem fecha com a seguradora, não de quem vende.
     */
    public const COMPANY_WIDE_ROLES = ['CEO', 'FinancialDirector', 'AdministrativeCoordinator'];

    public static function seesWholeCompany(?User $user): bool
    {
        return self::allows($user)
            && in_array($user->getRoleNames()->first(), self::COMPANY_WIDE_ROLES, true);
    }

    /**
     * LF-1710 — o âmbito das propostas de seguros que reviewProposals() serve
     * aos papéis de COMPANY_WIDE_ROLES (CEO, Direção Financeira, Coordenação
     * Administrativa), sem os filtros do pedido (datas, estado, pesquisa): a
     * empresa inteira. O controlador só aplica a estes papéis o recorte
     * ProductionScope::forViewer (que não lhes toca), repetido aqui para as
     * duas pontas não divergirem se a regra mudar.
     *
     * Só existe este ramo de propósito (revisão t41): os outros papéis (equipa,
     * consultor) continuam a viver no controlador, entrelaçados com os filtros,
     * e uma cópia aqui apodreceria. Para quem não vê a empresa inteira a query
     * vem vazia. O teste ReviewProposalsAccessParityTest compara-a com a lista
     * que a rota entrega.
     */
    public static function proposalsQuery(User $user): Builder
    {
        $base = Proposal::query()->byBusinessSectorSlug('insurances');

        if (! self::seesWholeCompany($user)) {
            return $base->whereRaw('1 = 0');
        }

        ProductionScope::forViewer($user, $base, 'proposals.creator_id');

        return $base;
    }

    /** LF-1953 — os papéis que veem a rede toda em reviewProposals() (o ramo sem recorte de equipa). */
    public const NETWORK_ROLES = ['CEO', 'Coordinator', 'NationalCoordinator', 'FinancialDirector', 'AdministrativeCoordinator'];

    /** LF-1953 — os papéis a quem reviewProposals() recorta pela equipa (getTeamViewScope + o próprio). */
    public const TEAM_ROLES = ['TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager'];

    /**
     * LF-1953 — as propostas de seguros que «Rever Propostas» mostra a ESTE
     * utilizador, para TODOS os papéis com ramo no controlador, sem os filtros
     * do pedido (datas, estado, pesquisa, user_id): é o que a Mida lista em
     * list_insurance_proposals. O Formando só tem dados de demonstração no
     * ecrã: aqui vem vazio, como para quem não entra.
     *
     * Não substitui proposalsQuery() (o motor «Precisa de ti» precisa só da
     * empresa inteira). O recorte de equipa não é copiado: vem do mesmo
     * getTeamViewScope() que o controlador chama. A tabela papel → ramo é a
     * única coisa repetida, e o MidaInsuranceProposalsParityTest compara esta
     * query com a lista da rota para cada papel: se um mudar sem o outro, fica
     * vermelho.
     */
    public static function visibleProposalsQuery(User $user): Builder
    {
        $base = Proposal::query()->byBusinessSectorSlug('insurances');
        $role = $user->getRoleNames()->first();

        if (! self::allows($user) || $role === 'Trainee') {
            return $base->whereRaw('1 = 0');
        }

        ProductionScope::forViewer($user, $base, 'proposals.creator_id');

        if (in_array($role, self::NETWORK_ROLES, true)) {
            return $base;
        }

        if (in_array($role, self::TEAM_ROLES, true)) {
            $ids = $user->getTeamViewScope()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $ids[] = (int) $user->id;

            return $base->where(fn ($q) => $q->whereIn('proposals.creator_id', $ids)->orWhereIn('proposals.assigned_id', $ids));
        }

        if ($role === 'Consultant') {
            return $base->where(fn ($q) => $q->where('proposals.creator_id', $user->id)->orWhere('proposals.assigned_id', $user->id));
        }

        // Um papel novo em ROLES sem ramo aqui: nada, nunca a rede toda.
        return $base->whereRaw('1 = 0');
    }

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
