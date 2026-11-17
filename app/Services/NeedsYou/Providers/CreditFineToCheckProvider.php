<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\FineExtraction;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use App\Services\NeedsYou\Support\Thresholds;
use Illuminate\Database\Eloquent\Builder;

/**
 * #6 «Conferir FINE do {banco} · {titular}» → Conferir: uma análise FINE
 * concluída (fine_extractions status completed, não expurgada) há menos de
 * Thresholds::FINE_UNCONFIRMED_HOURS, ainda não aplicada (sem bank_fines com
 * o mesmo ficheiro: a versão em lote de FineExtraction::isApplied), num
 * processo meu. Parcial (P): hoje a GC analisa a FINE ela própria, por isso
 * só apanha uma análise que ela deixou por confirmar.
 */
final class CreditFineToCheckProvider extends AbstractGcProvider
{
    public function key(): string
    {
        return 'credit_fine_to_check';
    }

    public function label(): string
    {
        return 'FINE por conferir';
    }

    public function priority(): int
    {
        return 50;
    }

    /** As análises por confirmar (base das duas subconsultas). */
    private function unconfirmed(): Builder
    {
        $cutoff = $this->now()->subHours(Thresholds::FINE_UNCONFIRMED_HOURS)->utc()->toDateTimeString();

        return FineExtraction::query()
            ->where('fine_extractions.status', FineExtraction::STATUS_COMPLETED)
            ->whereNull('fine_extractions.purged_at')
            ->whereNotNull('fine_extractions.stored_path')
            ->where('fine_extractions.created_at', '>=', $cutoff)
            ->whereNotExists(function ($q) {
                $q->from('bank_fines')
                    ->whereColumn('bank_fines.proposal_id', 'fine_extractions.proposal_id')
                    ->whereColumn('bank_fines.path', 'fine_extractions.stored_path');
            });
    }

    protected function query(User $user): Builder
    {
        return $this->managed($user)
            ->whereIn('proposals.id', $this->unconfirmed()->select('fine_extractions.proposal_id'))
            ->addSelect(['fine_bank' => $this->unconfirmed()
                ->select('fine_extractions.bank_name')
                ->whereColumn('fine_extractions.proposal_id', 'proposals.id')
                ->orderByDesc('fine_extractions.created_at')
                ->limit(1)]);
    }

    protected function orderBy(): string
    {
        return 'proposals.updated_at';
    }

    protected function columns(): array
    {
        return ['proposals.id', 'proposals.number', 'proposals.updated_at'];
    }

    protected function item(object $row): NeedsYouItem
    {
        $bank = trim((string) ($row->fine_bank ?? ''));

        return new NeedsYouItem(
            key: $this->key(),
            title: 'Conferir FINE' . ($bank !== '' ? " do {$bank}" : '') . ' · ' . NeedsYouItem::HOLDER_PLACEHOLDER,
            subtitle: 'A Mida já leu a ficha. Falta o teu ok.',
            actionLabel: 'Conferir',
            url: $this->processUrl($row),
            subjectType: CreditSide::SUBJECT_TYPE,
            subjectId: (int) $row->id,
        );
    }
}
