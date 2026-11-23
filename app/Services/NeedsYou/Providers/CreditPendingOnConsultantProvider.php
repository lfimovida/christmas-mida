<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use App\Support\ProcessManagementAccess;

/**
 * #4 «{titular} · {etapa}» · «Falta o teu passo» (quem entra em /processos,
 * menos o Formando em demonstração): os processos de crédito vivos cujo lado
 * efetivo é o do Consultor (C) e que são MEUS (criador ou responsável) — só as
 * próprias linhas, nunca a estrutura.
 */
final class CreditPendingOnConsultantProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'credit_pending_on_consultant';
    }

    public function label(): string
    {
        return 'Processos à espera do consultor';
    }

    public function priority(): int
    {
        return 30;
    }

    public function appliesTo(User $user): bool
    {
        return in_array((string) $user->getRoleNames()->first(), ProcessManagementAccess::midaRoles(), true);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $query = CreditSide::whereEffectiveSide(CreditSide::liveQuery(), CreditSide::CONSULTANT)
            ->where(fn ($q) => $q->where('proposals.creator_id', $user->id)->orWhere('proposals.assigned_id', $user->id));

        $count = (int) (clone $query)->count();
        if ($count < 1) {
            return $this->empty();
        }

        $rows = $query->orderBy('proposals.updated_at')->orderBy('proposals.id')->limit($limit)
            ->get(['proposals.id', 'proposals.number', 'proposals.stage', 'proposals.updated_at']);

        $items = $rows->map(fn ($row) => new NeedsYouItem(
            key: $this->key(),
            title: NeedsYouItem::HOLDER_PLACEHOLDER . ' · ' . $row->stage,
            subtitle: 'Falta o teu passo.',
            actionLabel: 'Abrir',
            url: route('process.detail', ['processId' => $row->detailKey()]),
            dueAt: $row->updated_at,
            subjectType: CreditSide::SUBJECT_TYPE,
            subjectId: (int) $row->id,
        ))->all();

        return $this->group($count, $items, route('processes'));
    }
}
