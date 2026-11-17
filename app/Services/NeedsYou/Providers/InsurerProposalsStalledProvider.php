<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use App\Support\ReviewProposalsAccess;

/**
 * #17 «{N} propostas paradas na seguradora há mais de 7 dias» (CEO, Direção
 * Financeira, Coordenação Administrativa: a empresa inteira). Propostas de
 * seguros num «Pendente…» da seguradora (Thresholds::INSURER_STALLED_SLUGS,
 * sem a validação interna) cuja última mudança de estado
 * (proposal_status_histories, ou updated_at sem histórico) tem mais de
 * Thresholds::INSURER_STALLED_DAYS. O âmbito é o de «Rever Propostas»
 * (ReviewProposalsAccess::proposalsQuery).
 */
final class InsurerProposalsStalledProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'insurer_proposals_stalled';
    }

    public function label(): string
    {
        return 'Propostas paradas na seguradora';
    }

    public function priority(): int
    {
        return 18;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return ReviewProposalsAccess::seesWholeCompany($user);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $statusIds = ProposalStatus::whereIn('slug', Thresholds::INSURER_STALLED_SLUGS)->pluck('id')->all();
        if ($statusIds === []) {
            return $this->empty();
        }

        $cutoff = $this->now()->subDays(Thresholds::INSURER_STALLED_DAYS)->utc()->toDateTimeString();
        $count = (int) ReviewProposalsAccess::proposalsQuery($user)
            ->whereIn('proposals.proposal_status_id', $statusIds)
            ->whereRaw(
                'COALESCE((SELECT MAX(h.created_at) FROM proposal_status_histories h WHERE h.proposal_id = proposals.id), proposals.updated_at) < ?',
                [$cutoff]
            )
            ->count();

        if ($count < 1) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: $this->plural($count, 'proposta parada', 'propostas paradas') . ' na seguradora há mais de ' . Thresholds::INSURER_STALLED_DAYS . ' dias',
            subtitle: 'Pendentes de elementos, aceitação, pagamento ou motivos médicos.',
            actionLabel: 'Ver',
            url: route('proposal.review', ['status_id' => ProposalStatus::PENDING_FILTER_VALUE]),
            severity: NeedsYouItem::SEVERITY_LATE,
            subjectType: 'insurance_pending',
            subjectId: 0,
        ), $count);
    }
}
