<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Models\ProposalStatusHistory;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use App\Services\WhatsAppConsentHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * LF-1646 — when a WhatsApp permission was given or withdrawn, on the public
 * RGPD page or on the staff card. They are the process-history rows
 * WhatsAppConsentHistory writes (found by its PREFIX), shown under «WhatsApp»
 * as internal rows: nothing here was sent to anyone. Access: the detail's.
 * The row's user is only the process's consultant (public page) or the staff
 * member (card); the text says who acted, so there is no «person» to filter.
 */
final class WhatsAppConsentSource extends TimelineSource
{
    public function key(): string { return 'whatsapp_consent'; }
    public function label(): string { return 'WhatsApp'; }
    public function rank(): int { return 8; }

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'proposal_status_histories.created_at'; }

    protected function base(TimelineContext $c): Builder
    {
        return ProposalStatusHistory::query()
            ->where('proposal_status_histories.proposal_id', $c->proposal->id)
            ->where('proposal_status_histories.description', 'like', addcslashes(WhatsAppConsentHistory::PREFIX, '\\%_') . '%');
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction === 'in' || $f->direction === 'out' || $f->person !== null) {
            $q->whereRaw('1 = 0');
        }
        if ($f->search) {
            $q->where('proposal_status_histories.description', 'like', self::like($f->search));
        }
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        return $rows->map(function (ProposalStatusHistory $h) {
            $text = substr((string) $h->description, strlen(WhatsAppConsentHistory::PREFIX));

            return $this->item($h->id, 'internal', $h->created_at, [
                'author'  => ['name' => 'Plataforma', 'role' => 'Registo', 'kind' => 'system'],
                'channel' => ['kind' => 'system', 'label' => 'Registo do consentimento'],
                'title'   => 'Consentimento WhatsApp',
                'preview' => self::preview($text),
                'body'    => $text,
            ]);
        })->all();
    }
}
