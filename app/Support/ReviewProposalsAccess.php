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
     * LF-1710 — o âmbito das propostas de seguros que reviewProposals() serve a
     * este papel, sem os filtros do pedido (datas, estado, pesquisa): a
     * empresa inteira para CEO/Coordenadores/DF/CA (os coordenadores sem a
     * produção pessoal do CEO, ProductionScope), a estrutura de VER para
     * DE/DDJ/GC, só as próprias para o Consultor e nenhuma para o Formando
     * (só dados de demonstração). Espelha os ramos do controlador, ramo a
     * ramo; o controlador mantém os seus porque os entrelaça com os filtros.
     */
    public static function proposalsQuery(User $user): Builder
    {
        $role = $user->getRoleNames()->first();
        $base = Proposal::query()->byBusinessSectorSlug('insurances');

        if (! self::allows($user) || $role === 'Trainee') {
            return $base->whereRaw('1 = 0');
        }

        ProductionScope::forViewer($user, $base, 'proposals.creator_id');

        if (in_array($role, ['CEO', 'Coordinator', 'NationalCoordinator', 'FinancialDirector', 'AdministrativeCoordinator'], true)) {
            return $base;
        }

        if (in_array($role, ['TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager'], true)) {
            $ids = $user->getTeamViewScope()->pluck('id')->push($user->id)->map(fn ($id) => (int) $id)->unique()->values()->all();

            return $base->where(fn ($q) => $q->whereIn('creator_id', $ids)->orWhereIn('assigned_id', $ids));
        }

        // Consultant
        return $base->where(fn ($q) => $q->where('creator_id', $user->id)->orWhere('assigned_id', $user->id));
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
