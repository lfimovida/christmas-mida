<?php

namespace App\Support;

use App\Http\Controllers\DashboardController;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;

/**
 * LF-1399 — de quem é que uma chefia comercial vê as comissões, os pagamentos
 * e a carteira.
 *
 * Decisão da reunião de 20/09/2026 (card LF-1399): a hierarquia vê o que os
 * seus subordinados estão a ganhar, mas só a subárvore própria, nunca a
 * empresa toda, nem os pares, nem os superiores.
 *
 *  - Diretor de Equipa e DDJ: toda a gente abaixo dele, a qualquer
 *    profundidade, na ProductionStructure (supervisions ativas primeiro, depois
 *    users.supervisor_id; com guarda de ciclo) — a árvore das carteiras, do
 *    Ranking e do rappel. Para o DE é a «equipa para VER» do LF-100264.
 *  - Coordenador Nacional: a rede de produção inteira (quem tem o papel de
 *    Consultor, DE ou DDJ), a mesma rede que o painel de carteiras já lhe
 *    mostra com nomes (LF-100408, DashboardController::walletScopeIds) e sem
 *    a produção pessoal do CEO (ProductionScope, LF-100341).
 *  - Qualquer outro papel: ninguém. A Direção Financeira e o CEO têm a vista
 *    financeira da empresa (/comissoes/financeira); esta é outra coisa.
 *
 * O próprio fica sempre de fora: as suas comissões estão em /comissoes.
 *
 * UMA função decide o âmbito; a página, a exportação e a ferramenta da Mida
 * (list_commission_months) chamam memberIds() e não o recalculam.
 */
final class HierarchyFinanceScope
{
    /** Quem entra na vista. É também o `role:` das rotas commissions.team*. */
    public const ROLES = ['TeamDirector', 'JuniorDistrictDirector', 'NationalCoordinator'];

    /** Os papéis que leem a rede de produção inteira em vez da subárvore. */
    public const NETWORK_ROLES = ['NationalCoordinator'];

    /**
     * União de papéis: um segundo papel nunca tira o acesso. Lê getRoleNames()
     * (e não hasAnyRole) para responder igual ao mapa da Mida, que também o lê.
     */
    public static function allows(?User $user): bool
    {
        return $user !== null && self::holds($user, self::ROLES);
    }

    private static function holds(User $user, array $roles): bool
    {
        return $user->getRoleNames()->intersect($roles)->isNotEmpty();
    }

    /**
     * Os ids cujas comissões, pagamentos e carteira o utilizador pode ver,
     * sem ele próprio. Vazio = ninguém.
     *
     * A árvore é a ProductionStructure (revisão do #820): a linha ativa de
     * `supervisions` primeiro, senão `users.supervisor_id` — a mesma que o
     * painel de carteiras, o Ranking e o rappel de equipa leem. Com só o
     * supervisor_id, um consultor mudado de equipa por `supervisions` ficava
     * com o dinheiro à vista do DE antigo e escondido do novo.
     *
     * Duas consultas para a estrutura (cacheada por pedido) e o resultado
     * memorizado por pedido e por observador: a Mida chama covers() a cada
     * ferramenta sem refazer a árvore.
     *
     * @return list<int>
     */
    public static function memberIds(?User $viewer): array
    {
        if (! self::allows($viewer)) {
            return [];
        }

        $attributes = request()->attributes;
        $cache = $attributes->get(self::class, []);
        if (isset($cache[(int) $viewer->id])) {
            return $cache[(int) $viewer->id];
        }

        $structure = ProductionStructure::forRequest();

        // A mesma decisão do painel de carteiras (DashboardController::
        // walletScopeIds): a rede inteira só quando o PRIMEIRO papel é o
        // Coordenador Nacional; qualquer outro papel admitido lê a subárvore.
        if (self::readsNetwork($viewer)) {
            // whereHas e não User::role(): este lança RoleDoesNotExist numa
            // base onde um dos papéis ainda não foi criado.
            $ids = User::whereHas('roles', fn ($q) => $q->whereIn('name', DashboardController::NETWORK_MARKER_ROLES))
                ->pluck('id')->all();
            $ids = array_diff(array_map('intval', $ids), ProductionScope::excludedOwnerIds());
        } else {
            $ids = $structure->descendantIds((int) $viewer->id);
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        // Nunca o próprio nem um superior: um ciclo (dados à mão ou
        // importados, LF-100119) pendura o superior debaixo do observador, e a
        // subárvore traria-o com as comissões dele.
        $ids = array_values(array_diff($ids, [(int) $viewer->id], self::ancestorIds($structure, (int) $viewer->id)));

        $cache[(int) $viewer->id] = $ids;
        $attributes->set(self::class, $cache);

        return $ids;
    }

    /** A rede inteira: só quando o primeiro papel é um dos NETWORK_ROLES (como walletScopeIds). */
    public static function readsNetwork(User $viewer): bool
    {
        return in_array(str_replace(' ', '', (string) $viewer->getRoleNames()->first()), self::NETWORK_ROLES, true);
    }

    /**
     * Esquece o que este pedido já calculou (a estrutura e os âmbitos). Para
     * quem muda a hierarquia a meio do mesmo pedido — na prática, os testes.
     */
    public static function flush(): void
    {
        request()->attributes->remove(self::class);
        request()->attributes->remove(ProductionStructure::class);
    }

    /**
     * A cadeia de superiores pelo pai efetivo, com guarda de ciclo.
     *
     * @return list<int>
     */
    private static function ancestorIds(ProductionStructure $structure, int $viewerId): array
    {
        $seen = [$viewerId => true];
        $ancestors = [];
        $next = $structure->parentOf($viewerId);

        while ($next !== null && ! isset($seen[$next])) {
            $seen[$next] = true;
            $ancestors[] = $next;
            $next = $structure->parentOf($next);
        }

        return $ancestors;
    }

    public static function covers(?User $viewer, int $targetId): bool
    {
        return in_array($targetId, self::memberIds($viewer), true);
    }

    /**
     * Valor em carteira por pessoa: a mesma conta do /equipa
     * (StaffController::index, LF-100196) — apólices ativas, sem data de
     * anulação e cujo estado de pagamento não é «cancelled» —, numa consulta
     * só para o conjunto inteiro.
     *
     * @param  list<int>  $userIds
     * @return array<int, float> id => valor (quem não tem apólices fica a 0)
     */
    public static function walletValues(array $userIds): array
    {
        $values = array_fill_keys($userIds, 0.0);
        if ($userIds === []) {
            return $values;
        }

        $activeId = PolicyStatus::where('slug', 'active')->value('id') ?? 0;

        Policy::whereIn('user_id', $userIds)
            ->where('policy_status_id', $activeId)
            ->whereNull('cancel_date')
            ->where('current_payment_status', '!=', 'cancelled')
            ->get(['id', 'user_id', 'base_api', 'complementary_api'])
            ->groupBy('user_id')
            ->each(function ($policies, $userId) use (&$values) {
                $values[(int) $userId] = round($policies->sum(fn (Policy $p) => $p->getValorCarteira()), 2);
            });

        return $values;
    }
}
