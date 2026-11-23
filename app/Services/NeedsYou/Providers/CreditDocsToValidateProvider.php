<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use Illuminate\Database\Eloquent\Builder;

/**
 * #5 «Validar documentos · {titular}» → Validar: os meus processos vivos com
 * pelo menos um documento de slot por validar (o predicado de
 * MidaDigestService::processDocuments; os documentos do imóvel não contam).
 * Idade = docs_submitted_at.
 */
final class CreditDocsToValidateProvider extends AbstractGcProvider
{
    public function key(): string
    {
        return 'credit_docs_to_validate';
    }

    public function label(): string
    {
        return 'Documentos por validar';
    }

    public function priority(): int
    {
        return 40;
    }

    protected function query(User $user): Builder
    {
        return $this->managed($user)->whereIn('proposals.id', CreditSide::pendingDocumentProposalIds());
    }

    protected function orderBy(): string
    {
        return 'proposals.docs_submitted_at';
    }

    protected function columns(): array
    {
        return ['proposals.id', 'proposals.number', 'proposals.docs_submitted_at'];
    }

    protected function item(object $row): NeedsYouItem
    {
        $days = $row->docs_submitted_at ? $this->daysSince($row->docs_submitted_at) : null;
        $when = $days === null ? 'Submetidos.' : 'Submetidos ' . $this->agoDays($days) . '.';

        return new NeedsYouItem(
            key: $this->key(),
            title: 'Validar documentos · ' . NeedsYouItem::HOLDER_PLACEHOLDER,
            subtitle: $when . ' Se devolveres, o prazo do cliente recomeça.',
            actionLabel: 'Validar',
            url: $this->processUrl($row),
            dueAt: $this->carbon($row->docs_submitted_at),
            severity: ($days ?? 0) >= 3 ? NeedsYouItem::SEVERITY_LATE : NeedsYouItem::SEVERITY_NORMAL,
            subjectType: CreditSide::SUBJECT_TYPE,
            subjectId: (int) $row->id,
        );
    }
}
