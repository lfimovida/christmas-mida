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
 *
 * LF-100694 (André 09/11, validação do cliente de 05/11, ponto 7) — o
 * Formando e o Consultor sem equipa deixam de ver o organograma. Com o âmbito
 * `propria_estrutura` a página só lhes mostrava o superior e eles próprios.
 * Os papéis de TEAM_ONLY_ROLES leem só quando têm alguém ativo abaixo deles
 * ou quando a definição de âmbito lhes dá a rede inteira (decisão da L&F em
 * Definições Gerais, sem PR). Fica dentro de allows(), por isso o
 * controlador, o cartão e o mapa da Mida seguem juntos. Um papel fora desta
 * lista (DE, Coordenador…) continua a abrir pela união de papéis.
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

    /**
     * LF-100694 — leem só com equipa (alguém ativo abaixo) ou com a definição
     * de âmbito em `rede_inteira`. Continuam em roles(): a entrada é por
     * pessoa, não por papel (o manual filtra por papel e mantém o artigo).
     */
    public const TEAM_ONLY_ROLES = ['Consultant', 'Trainee'];

    /**
     * Quem reestrutura a hierarquia (arrastar, mudar o superior). Era privada
     * no OrganogramaController (EDIT_ROLES); a lista é a mesma. Coerente com a
     * gestão de pessoal: os papéis que ali mudam o superior de QUALQUER
     * pessoa, sem recorte de equipa (DE e DDJ ficam de fora de propósito).
     */
    public const EDIT_ROLES = [
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'AdministrativeCoordinator',
        'FinancialDirector',
    ];

    /** A regra do controlador (assertCanRestructure): o PRIMEIRO papel. */
    public static function canRestructure(?User $user): bool
    {
        return $user !== null && in_array($user->getRoleNames()->first(), self::EDIT_ROLES, true);
    }

    /**
     * LF-1710 — quem pode ligar QUALQUER pessoa sem supervisor: reestrutura e
     * vê a rede inteira. O Coordenador Nacional só liga órfãos abaixo do seu
     * nível, dentro da sua rede (moveRefusal), e quem a definição de âmbito
     * restringe à própria estrutura só mexe nela — nenhum dos dois pode
     * resolver a lista «Sem supervisor» da empresa, por isso não a recebe.
     */
    public static function restructuresWholeNetwork(?User $user): bool
    {
        return self::canRestructure($user)
            && ! $user->hasRole('NationalCoordinator')
            && ! VisibilityScope::restrictsToOwnStructure($user, self::roles());
    }

    /**
     * Quem o organograma desenha: toda a gente menos o papel «Inativo»
     * (OrganogramaController::activeUsers). O fornecedor «pessoas sem
     * supervisor» do motor «Precisa de ti» conta sobre o MESMO conjunto.
     */
    public static function activeUsersQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return User::query()->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Inactive'));
    }

    /**
     * LF-1687 — o topo da hierarquia: ninguém está acima do CEO, por isso ele
     * nunca está «sem supervisor». No organograma é a raiz da árvore mesmo sem
     * ninguém ativo abaixo (OrganogramaController::buildTree), e o motor
     * «Precisa de ti» não o conta (UsersWithoutSupervisorProvider) — numa
     * empresa só com o CEO a lista «Sem supervisor» está vazia, não diz «1».
     */
    public const HIERARCHY_ROOT_ROLES = ['CEO'];

    /** O papel (o primeiro, como node() do organograma) é o topo da hierarquia? */
    public static function isHierarchyRoot(?string $role): bool
    {
        return $role !== null && in_array($role, self::HIERARCHY_ROOT_ROLES, true);
    }

    /** Os utilizadores ativos do topo da hierarquia (para o NOT IN do fornecedor). */
    public static function hierarchyRootUsersQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return self::activeUsersQuery()->whereHas('roles', fn ($q) => $q->whereIn('name', self::HIERARCHY_ROOT_ROLES));
    }

    /** @return list<string> STAFF_ROLES ∪ os papéis da definição de âmbito. */
    public static function roles(): array
    {
        return array_values(array_unique([...self::STAFF_ROLES, ...array_keys(VisibilityScope::ROLES)]));
    }

    /**
     * As duas partes: o papel (roleAllows, que a capacidade organograma.ver
     * substitui no LF-100668) e a condição por pessoa (LF-100694).
     */
    public static function allows(?User $user): bool
    {
        return self::roleAllows($user) && self::passesTeamCondition($user);
    }

    /** A parte por papel: união de papéis (hasAnyRole), como StaffManagementAccess. */
    public static function roleAllows(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::roles());
    }

    /**
     * LF-100694 — a parte por pessoa, como o âmbito por registo (fica
     * verificação de código, não capacidade). Verdadeira para quem tem um papel
     * que lê sem condição; para os de TEAM_ONLY_ROLES, só com a definição em
     * `rede_inteira` ou com alguém ativo abaixo.
     */
    public static function passesTeamCondition(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $unconditional = array_values(array_diff(self::roles(), self::TEAM_ONLY_ROLES));
        if ($user->hasAnyRole($unconditional)) {
            return true;
        }

        return ! VisibilityScope::restrictsToOwnStructure($user, self::roles())
            || self::hasActiveTeam($user);
    }

    /**
     * Alguém ativo abaixo, como o organograma o desenha: um subordinado
     * inativo não conta, mas a pessoa ativa por baixo dele sim (LF-100323).
     * Uma consulta no caso comum (ninguém abaixo); a árvore só quando há.
     */
    private static function hasActiveTeam(User $user): bool
    {
        // Por gravar não tem ninguém abaixo na BD (e com id null a consulta
        // seria `supervisor_id IS NULL`: toda a gente sem superior contaria).
        if (! $user->exists) {
            return false;
        }

        if (! User::query()->where('supervisor_id', $user->id)->exists()) {
            return false;
        }

        $below = array_values(array_diff(SupervisionHistory::descendantIds($user->id), [$user->id]));

        return $below !== [] && User::query()
            ->whereIn('id', $below)
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Inactive'))
            ->exists();
    }
}
