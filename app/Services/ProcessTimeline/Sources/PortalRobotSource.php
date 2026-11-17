<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Models\ProposalStatusHistory;
use App\Services\PortalRobot\PortalRobotHistory;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * LF-1628 — the portal robot's entry and exit (and refusals, sessions that
 * ended without entry) on the process timeline, under «Automáticos». They
 * are the process-history rows PortalRobotHistory writes; on a credit
 * process that history has no other screen (Ricardo, 06/11). Access: the
 * detail's, like «Automáticos». Internal: nothing here went to the client
 * (the closure email is its own «Automáticos» row).
 */
final class PortalRobotSource extends TimelineSource
{
    public function key(): string { return 'portal_robot'; }
    public function label(): string { return 'Robô dos portais'; }
    public function rank(): int { return 7; }

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'proposal_status_histories.created_at'; }

    protected function base(TimelineContext $c): Builder
    {
        return ProposalStatusHistory::query()
            ->where('proposal_status_histories.proposal_id', $c->proposal->id)
            ->whereNull('proposal_status_histories.user_id')
            ->where('proposal_status_histories.description', 'like', addcslashes(PortalRobotHistory::PREFIX, '\\%_') . '%');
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
            $text = ucfirst(substr((string) $h->description, strlen(PortalRobotHistory::PREFIX)));

            return $this->item($h->id, 'internal', $h->created_at, [
                'author'  => ['name' => 'Plataforma', 'role' => 'Automático', 'kind' => 'system'],
                'channel' => ['kind' => 'system', 'label' => 'Pelo sistema (automático)'],
                'title'   => 'Robô dos portais',
                'preview' => self::preview($text),
                'body'    => $text,
            ]);
        })->all();
    }
}
