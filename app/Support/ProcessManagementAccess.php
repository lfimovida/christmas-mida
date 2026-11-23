<?php

namespace App\Support;

use App\Models\Proposal;
use App\Models\User;
use App\Services\MockModeService;
use Illuminate\Database\Eloquent\Builder;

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
    public const SEES_EVERY_PROCESS_ROLES = ['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'];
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

    /**
     * LF-100350 — os papéis a que a Mida mostra processos: os mesmos que
     * entram em /processos (ROLES), menos o Formando. O Formando entra em
     * /processos em modo de demonstração (dados fictícios); a Mida não tem
     * dados de demonstração, por isso só lhe podia mostrar processos reais,
     * que a plataforma não lhe oferece.
     *
     * @return list<string>
     */
    public static function midaRoles(): array
    {
        return array_values(array_diff(self::ROLES, ['Trainee']));
    }

    public static function allows(?User $user): bool
    {
        return $user !== null && in_array($user->getRoleNames()->first(), self::ROLES, true);
    }

    /** Scope of the process list/detail; credit team managers use case assignment, not their subtree. */
    public static function proposalsQuery(User $user): Builder
    {
        $role = $user->getRoleNames()->first();
        $base = Proposal::where('business_sector_id', 2);
        if ($role === 'Trainee' && MockModeService::isMockModeEnabled()) {
            return $base->whereRaw('1 = 0');
        }
        if ($role === 'CreditTeamManager') {
            return $base->where(fn ($q) => $q->where('credit_manager_id', $user->id)->orWhere('creator_id', $user->id)->orWhere('assigned_id', $user->id));
        }
        $ids = self::scopePersonIds($user);
        if ($ids === null) {
            return $base;
        }
        return $base->where(fn ($q) => $q->whereIn('creator_id', $ids)->orWhereIn('assigned_id', $ids));
    }

    /**
     * LF-1710 — a fila de triagem: processos de crédito vivos sem Gestor(a) de
     * Crédito, no âmbito deste utilizador. Era privada no
     * ProcessManagementController (unassignedQuery); agora serve a página
     * /processos e o fornecedor «processos sem gestora» do motor «Precisa de
     * ti» com a MESMA consulta. Desde a LF-148 só uma gestora fica com o
     * processo que cria, por isso cobre as submissões do site público e tudo o
     * que é criado na app por outra pessoa.
     */
    public static function unassignedQuery(User $user): Builder
    {
        return self::proposalsQuery($user)
            ->whereNotIn('stage', Proposal::COMPLETED_STAGES)
            ->whereNull('credit_manager_id');
    }

    /**
     * LF-1710 — quem vê os processos agrupados por gestora (e a fila «sem
     * gestora»): o CEO, a Super Gestora e, desde a decisão L&F de 2026-07-28,
     * o DDJ. Era privada no ProcessManagementController
     * (canViewCreditManagerGrouping); a lista é a mesma. O âmbito das linhas
     * continua a ser o de proposalsQuery(): o DDJ vê a sua estrutura.
     */
    public static function viewsCreditManagerGrouping(?User $user): bool
    {
        return $user !== null
            && in_array($user->getRoleNames()->first(), \App\Http\Controllers\ProcessManagementController::CREDIT_MANAGER_GROUPING_ROLES, true);
    }

    /**
     * As pessoas (criador / responsável) a que proposalsQuery() reduz os
     * processos deste utilizador; null quando o âmbito do papel não é um
     * conjunto de pessoas (vê tudo; a GC, por atribuição) e [] para o Formando
     * em demonstração (não vê nenhum real). É a MESMA lista que a consulta
     * aplica — a etiqueta da página (activeListFilters) lê-a daqui em vez de
     * a adivinhar (LF-100264).
     *
     * Para os papéis de estrutura é a equipa de VER (getTeamViewScope): um
     * Diretor de Equipa vê os processos da estrutura toda; editar continua no
     * canEditProposal() do controlador, com getTeamMembers().
     *
     * @return int[]|null
     */
    public static function scopePersonIds(User $user): ?array
    {
        $role = $user->getRoleNames()->first();
        if ($role === 'Trainee' && MockModeService::isMockModeEnabled()) {
            return [];
        }
        if (in_array($role, self::SEES_EVERY_PROCESS_ROLES, true) || $role === 'CreditTeamManager') {
            return null;
        }
        if (in_array($role, ['Consultant', 'AdministrativeCoordinator'], true)) {
            return [(int) $user->id];
        }

        return array_values(array_unique(array_map(
            'intval',
            RegionalCoordinators::teamViewScope($user)->pluck('id')->push($user->id)->all()
        )));
    }

    /**
     * LF-100290 — dos ids pedidos, os das pessoas que este âmbito alcança: as
     * únicas cujo NOME a lista pode mostrar num chip de filtro.
     *
     * Espelha proposalsQuery() ramo a ramo. Um id fora do âmbito sai daqui como
     * um id que não existe: sem isso, `?consultant_id=<id>` escrito à mão punha
     * «A mostrar apenas <nome>» por cima de um quadro a 0, e com ids
     * sequenciais o chip era um oráculo da lista de pessoas da empresa.
     *
     * Decisão: nenhum papel resolve o nome de quem não vê. Quem vê todos os
     * processos resolve qualquer id; a rede comercial resolve a sua estrutura
     * de VER (teamViewScope, LF-100264); a Gestora de Crédito resolve quem
     * aparece nos processos que lhe cabem; quem só vê os seus resolve-se a si.
     *
     * @param  array<int|string>  $ids
     * @return array<int>
     */
    public static function peopleInScope(User $user, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $role = $user->getRoleNames()->first();
        if ($role === 'Trainee' && MockModeService::isMockModeEnabled()) {
            return [];
        }
        if (in_array($role, self::SEES_EVERY_PROCESS_ROLES, true)) {
            return $ids;
        }
        if (in_array($role, ['Consultant', 'AdministrativeCoordinator'], true)) {
            return array_values(array_intersect($ids, [(int) $user->id]));
        }
        if ($role === 'CreditTeamManager') {
            $reached = self::proposalsQuery($user)
                ->where(fn ($q) => $q->whereIn('creator_id', $ids)->orWhereIn('assigned_id', $ids))
                ->get(['creator_id', 'assigned_id'])
                ->flatMap(fn ($p) => [(int) $p->creator_id, (int) $p->assigned_id])
                ->push((int) $user->id)
                ->all();

            return array_values(array_intersect($ids, $reached));
        }

        $scope = RegionalCoordinators::teamViewScope($user)->pluck('id')->map(fn ($id) => (int) $id)->push((int) $user->id)->all();

        return array_values(array_intersect($ids, $scope));
    }

    /**
     * LF-100446 — os documentos NÃO-identidade de um processo de crédito
     * (recibos, IRS, extratos, mapa do BdP, documentos do imóvel, respostas do
     * cliente por email, ficheiros da conversa WhatsApp). UMA regra para a
     * lista do detalhe, o ZIP, a porta genérica /documentos/{id}
     * (DocumentsController), os anexos do email ao cliente e a Mida.
     *
     * Por cargo e relação ao processo, nunca pelo is_interno («Interno
     * (pagamento de salário)»): decisão do André de 05/10/2026, a mesma que a
     * LF-100415 (#473) tomou para os documentos de identidade.
     *
     *  - CreditManager, CEO: todos.
     *  - CreditTeamManager (GC): os processos atribuídos a ela (LF-148).
     *  - FinancialDirector, AdministrativeCoordinator: os processos que já
     *    abrem (proposalsQuery) — os mesmos cargos transversais da regra do CC
     *    (IdentityDocumentAccess::TRANSVERSAL_ROLES), para o painel não mostrar
     *    a um cargo um CC que a regra do CC lhe recusa nem esconder-lhe os
     *    recibos ao lado do CC que ela lhe dá. O FD tinha-os pela caixa (é
     *    interno em prod); a AC passa a tê-los nos seus.
     *  - A rede comercial (Consultor, TD, DDJ, Coordenadores) não vê a
     *    documentação do crédito — como no CC de crédito. O Consultor só
     *    SUBMETE no seu (canEditProposal, LF-253).
     *  - Os restantes (OperationsDirector, Trainee, …): não.
     */
    public const DOCUMENT_ROLES_IN_SCOPE = ['FinancialDirector', 'AdministrativeCoordinator'];

    public static function canViewDocuments(User $user, Proposal $proposal): bool
    {
        $role = $user->getRoleNames()->first();
        if (in_array($role, ['CreditManager', 'CEO'], true)) {
            return true;
        }
        if ($role === 'CreditTeamManager') {
            return self::proposalAssignedToGc($proposal, $user);
        }
        if (in_array($role, self::DOCUMENT_ROLES_IN_SCOPE, true)) {
            return self::proposalsQuery($user)->whereKey($proposal->id)->exists();
        }

        return false;
    }

    public static function hidesDocumentPanels(User $user): bool
    {
        return in_array($user->getRoleNames()->first(), ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'], true);
    }

    public static function offersDocumentReview(User $user): bool
    {
        $role = $user->getRoleNames()->first();

        // LF-100446: os cargos a quem canViewDocuments pode dizer que sim — por
        // cargo, sem o is_interno.
        return self::allows($user) && !self::hidesDocumentPanels($user)
            && in_array($role, ['CreditManager', 'CreditTeamManager', 'CEO', ...self::DOCUMENT_ROLES_IN_SCOPE], true);
    }

    public static function proposalAssignedToGc(Proposal $proposal, User $user): bool
    {
        return (int) $proposal->credit_manager_id === (int) $user->id
            || (int) $proposal->creator_id === (int) $user->id
            || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $user->id);
    }
}
