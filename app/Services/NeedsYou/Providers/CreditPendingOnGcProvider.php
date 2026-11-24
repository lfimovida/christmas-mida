<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use Illuminate\Database\Eloquent\Builder;

/**
 * #9 «{titular} · {etapa}» (o apanha-tudo «A bola está contigo»): processos
 * meus com lado efetivo GC, fora das etapas que #5 e #8 já cobrem
 * («Documentos em validação», «Documentos Aprovados») e sem documentos por
 * validar (#5 apanha-os em qualquer etapa). Disjunto por construção.
 */
final class CreditPendingOnGcProvider extends AbstractGcProvider
{
    public function key(): string
    {
        return 'credit_pending_on_gc';
    }

    public function label(): string
    {
        return 'A bola está contigo';
    }

    public function priority(): int
    {
        return 80;
    }

    protected function query(User $user): Builder
    {
        return CreditSide::whereEffectiveSide($this->managed($user), CreditSide::GC)
            ->whereNotIn('proposals.stage', [CreditSide::STAGE_DOCS_IN_VALIDATION, CreditSide::STAGE_DOCS_APPROVED])
            ->whereNotIn('proposals.id', CreditSide::pendingDocumentProposalIds());
    }

    protected function orderBy(): string
    {
        return 'proposals.updated_at';
    }

    protected function columns(): array
    {
        return ['proposals.id', 'proposals.number', 'proposals.stage', 'proposals.updated_at'];
    }

    protected function item(object $row): NeedsYouItem
    {
        return new NeedsYouItem(
            key: $this->key(),
            title: NeedsYouItem::HOLDER_PLACEHOLDER . ' · ' . $row->stage,
            subtitle: 'A bola está contigo.',
            actionLabel: 'Abrir',
            url: $this->processUrl($row),
            dueAt: $this->carbon($row->updated_at),
            subjectType: CreditSide::SUBJECT_TYPE,
            subjectId: (int) $row->id,
        );
    }
}
