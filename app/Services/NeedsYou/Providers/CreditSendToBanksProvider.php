<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use Illuminate\Database\Eloquent\Builder;

/**
 * #8 «Enviar aos bancos · {titular}» → Enviar: etapa «Documentos Aprovados»
 * sem primeiro envio aos bancos (banks_first_sent_at), num processo meu.
 * Idade = docs_approved_at. Sem sugestão de banco (caiu).
 */
final class CreditSendToBanksProvider extends AbstractGcProvider
{
    public function key(): string
    {
        return 'credit_send_to_banks';
    }

    public function label(): string
    {
        return 'Por enviar aos bancos';
    }

    public function priority(): int
    {
        return 70;
    }

    protected function query(User $user): Builder
    {
        return $this->managed($user)
            ->where('proposals.stage', CreditSide::STAGE_DOCS_APPROVED)
            ->whereNull('proposals.banks_first_sent_at');
    }

    protected function orderBy(): string
    {
        return 'proposals.docs_approved_at';
    }

    protected function columns(): array
    {
        return ['proposals.id', 'proposals.number', 'proposals.docs_approved_at'];
    }

    protected function item(object $row): NeedsYouItem
    {
        $days = $row->docs_approved_at ? $this->daysSince($row->docs_approved_at) : null;

        return new NeedsYouItem(
            key: $this->key(),
            title: 'Enviar aos bancos · ' . NeedsYouItem::HOLDER_PLACEHOLDER,
            subtitle: $days === null ? 'Documentos aprovados.' : 'Documentos aprovados ' . $this->agoDays($days) . '.',
            actionLabel: 'Enviar',
            url: $this->processUrl($row),
            dueAt: $this->carbon($row->docs_approved_at),
            severity: ($days ?? 0) >= 2 ? NeedsYouItem::SEVERITY_LATE : NeedsYouItem::SEVERITY_NORMAL,
            subjectType: CreditSide::SUBJECT_TYPE,
            subjectId: (int) $row->id,
        );
    }
}
