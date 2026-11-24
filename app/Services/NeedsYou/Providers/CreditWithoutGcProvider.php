<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Support\ProcessManagementAccess;

/**
 * #11 «{N} processos de crédito sem gestora» (Qe b: quem vê o agrupamento por
 * gestora e pode atribuir — CEO, Super Gestora, DDJ na sua estrutura). A
 * MESMA consulta da fila /processos/sem-gestora
 * (ProcessManagementAccess::unassignedQuery).
 */
final class CreditWithoutGcProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'credit_without_gc';
    }

    public function label(): string
    {
        return 'Processos de crédito sem gestora';
    }

    public function priority(): int
    {
        return 15;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return ProcessManagementAccess::viewsCreditManagerGrouping($user);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $count = (int) ProcessManagementAccess::unassignedQuery($user)->count();
        if ($count < 1) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: $this->plural($count, 'processo de crédito sem gestora', 'processos de crédito sem gestora'),
            subtitle: 'Chegaram sem gestora atribuída.',
            actionLabel: 'Distribuir',
            url: route('process.credit-manager.unassigned'),
            subjectType: 'credit_unassigned',
            subjectId: 0,
        ), $count);
    }
}
