<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\ProposalClientReport;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use Illuminate\Database\Eloquent\Builder;

/**
 * #7 «Escrever relatório · {titular}» → Rever rascunho / Escrever: etapa
 * «Simulação banco», bancos já responderam (banks_responded_at), sem relatório
 * enviado ao cliente (proposal_client_reports.status = sent), num processo
 * meu. «Rascunho preparado pela Mida.» quando há ai_draft_generated_at.
 */
final class CreditReportToWriteProvider extends AbstractGcProvider
{
    public function key(): string
    {
        return 'credit_report_to_write';
    }

    public function label(): string
    {
        return 'Relatório ao cliente por escrever';
    }

    public function priority(): int
    {
        return 60;
    }

    protected function query(User $user): Builder
    {
        return $this->managed($user)
            ->where('proposals.stage', CreditSide::STAGE_BANK_SIMULATION)
            ->whereNotNull('proposals.banks_responded_at')
            ->whereNotIn('proposals.id', ProposalClientReport::query()->select('proposal_id')->where('status', 'sent'))
            ->addSelect(['ai_draft_at' => ProposalClientReport::query()
                ->select('ai_draft_generated_at')
                ->whereColumn('proposal_client_reports.proposal_id', 'proposals.id')
                ->limit(1)]);
    }

    protected function orderBy(): string
    {
        return 'proposals.banks_responded_at';
    }

    protected function columns(): array
    {
        return ['proposals.id', 'proposals.number', 'proposals.banks_responded_at'];
    }

    protected function item(object $row): NeedsYouItem
    {
        $draft = ! empty($row->ai_draft_at);

        return new NeedsYouItem(
            key: $this->key(),
            title: 'Escrever relatório · ' . NeedsYouItem::HOLDER_PLACEHOLDER,
            subtitle: 'Os bancos responderam.' . ($draft ? ' Rascunho preparado pela Mida.' : ''),
            actionLabel: $draft ? 'Rever rascunho' : 'Escrever',
            url: $this->processUrl($row),
            dueAt: $this->carbon($row->banks_responded_at),
            subjectType: CreditSide::SUBJECT_TYPE,
            subjectId: (int) $row->id,
        );
    }
}
