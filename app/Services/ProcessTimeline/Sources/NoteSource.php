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
    /** assigned_to inclui o cliente (ou «ambos») E a via é email ou WhatsApp. */
    private const TO_CLIENT_SQL = "((process_notes.assigned_to = 'ambos' OR FIND_IN_SET('cliente', process_notes.assigned_to) > 0)"
        . " AND (process_notes.delivery_channels LIKE '%\"email\"%' OR process_notes.delivery_channels LIKE '%\"whatsapp\"%'))";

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
        // Uma nota atribuída ao Cliente por Email ou WhatsApp SAI ao cliente
        // («out»); as outras ficam internas.
        if ($f->direction === 'in') {
            $q->whereRaw('1 = 0');
        } elseif ($f->direction === 'out') {
            $q->whereRaw(self::TO_CLIENT_SQL);
        } elseif ($f->direction === 'internal') {
            $q->whereRaw('NOT COALESCE(' . self::TO_CLIENT_SQL . ', 0)');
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

            $toClient = self::reachesClient($n);

            $item = $this->item($n->id, $toClient ? 'out' : 'internal', $n->created_at, [
                'author'  => ['name' => $n->user?->name ?? 'Utilizador removido', 'role' => $role, 'kind' => 'staff'],
                'title'   => 'Nota',
                'preview' => self::preview($n->note),
                'body'    => (string) $n->note,
                'meta'    => [
                    'assigned_to'       => $n->assigned_to,
                    'delivery_channels' => $n->delivery_channels ?? [],
                ],
            ]);
            $item['_match'] = $toClient && in_array('whatsapp', $n->delivery_channels ?? [], true) && $n->user_id
                ? sha1($n->user_id . '|' . trim((string) $n->note)) : null;

            return $item;
        })->all();
    }

    private static function reachesClient(ProcessNote $n): bool
    {
        $targets = $n->assigned_to === 'ambos' ? ['consultor', 'cliente'] : array_map('trim', explode(',', (string) $n->assigned_to));

        return in_array('cliente', $targets, true)
            && array_intersect(['email', 'whatsapp'], $n->delivery_channels ?? []) !== [];
    }
}
