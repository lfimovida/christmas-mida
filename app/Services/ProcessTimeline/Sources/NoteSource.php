<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Http\Controllers\ProcessManagementController;
use App\Models\ProcessNote;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * «Notas sobre o processo». Acesso: o do próprio detalhe — hoje o cartão de
 * notas desenha-se para quem abre o processo, sem regra adicional.
 */
final class NoteSource extends TimelineSource
{
    public function key(): string { return 'note'; }
    public function label(): string { return 'Notas'; }
    public function rank(): int { return 1; }

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'process_notes.created_at'; }

    protected function base(TimelineContext $c): Builder
    {
        return ProcessNote::query()->where('process_notes.proposal_id', $c->proposal->id);
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction !== null && $f->direction !== 'internal') {
            $q->whereRaw('1 = 0');
        }
        if ($f->person !== null) {
            $q->where('process_notes.user_id', $f->person);
        }
        if ($f->search) {
            $q->where('process_notes.note', 'like', self::like($f->search));
        }
    }

    public function people(TimelineContext $c): array
    {
        return $this->base($c)->join('users', 'users.id', '=', 'process_notes.user_id')
            ->distinct()->pluck('users.name', 'users.id')->all();
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        $rows->load('user.roles');

        return $rows->map(function (ProcessNote $n) {
            $role = ProcessManagementController::roleDisplayLabel($n->user);

            return $this->item($n->id, 'internal', $n->created_at, [
                'author'  => ['name' => $n->user?->name ?? 'Utilizador removido', 'role' => $role, 'kind' => 'staff'],
                'title'   => 'Nota',
                'preview' => self::preview($n->note),
                'body'    => (string) $n->note,
                'meta'    => [
                    'assigned_to'       => $n->assigned_to,
                    'delivery_channels' => $n->delivery_channels ?? [],
                ],
            ]);
        })->all();
    }
}
