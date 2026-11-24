<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Support\OrganogramaAccess;

/**
 * #16 «{N} pessoas sem supervisor no organograma» (quem reestrutura a rede
 * inteira: Qe b). O conjunto «Sem supervisor» de OrganogramaController::buildTree,
 * numa só contagem SQL com a mesma regra: ativos, sem superior ativo, sem
 * ninguém ativo abaixo e fora do topo da hierarquia (o CEO é a raiz, nunca
 * «sem supervisor»: OrganogramaAccess::HIERARCHY_ROOT_ROLES).
 * UsersWithoutSupervisorProviderTest compara com a árvore.
 */
final class UsersWithoutSupervisorProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'users_without_supervisor';
    }

    public function label(): string
    {
        return 'Pessoas sem supervisor no organograma';
    }

    public function priority(): int
    {
        return 12;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return OrganogramaAccess::restructuresWholeNetwork($user);
    }

    public static function count(): int
    {
        $active = fn () => OrganogramaAccess::activeUsersQuery()->select('users.id');

        return (int) OrganogramaAccess::activeUsersQuery()
            // sem superior, ou com um superior que não está no conjunto ativo
            ->where(fn ($q) => $q->whereNull('users.supervisor_id')->orWhereNotIn('users.supervisor_id', $active()))
            // e sem ninguém ativo abaixo (NOT IN sem NULLs: o filtro whereNotNull é obrigatório)
            ->whereNotIn('users.id', OrganogramaAccess::activeUsersQuery()->whereNotNull('users.supervisor_id')->select('users.supervisor_id'))
            // e não é o topo da hierarquia (LF-1687: o CEO nunca está «sem supervisor»)
            ->whereNotIn('users.id', OrganogramaAccess::hierarchyRootUsersQuery()->select('users.id'))
            ->count();
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $count = self::count();
        if ($count < 1) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: $this->plural($count, 'pessoa sem supervisor', 'pessoas sem supervisor') . ' no organograma',
            subtitle: 'Liga cada uma ao superior certo.',
            actionLabel: 'Ver',
            url: route('organograma.index'),
            subjectType: 'organogram',
            subjectId: 0,
        ), $count);
    }
}
