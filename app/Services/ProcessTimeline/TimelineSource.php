<?php

namespace App\Services\ProcessTimeline;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Uma fonte da timeline (LF-100452): sabe dizer se o utilizador a pode ver,
 * trazer a sua página já filtrada e ordenada, e normalizar as linhas.
 *
 * A ordem global é (instante desc, rank da fonte desc, id desc) — total e
 * estável, por isso o cursor [instante, rank, id] nunca repete nem salta um
 * item, mesmo com dois eventos no mesmo segundo.
 *
 * Cada fonte autoriza-se a SI: `allowed()` é a regra que o ecrã antigo dessa
 * fonte já aplicava. Uma fonte não permitida nem chega a ser consultada.
 */
abstract class TimelineSource
{
    abstract public function key(): string;

    abstract public function label(): string;

    /** Desempate entre fontes no mesmo segundo; único por fonte. */
    abstract public function rank(): int;

    abstract public function allowed(TimelineContext $c): bool;

    /** Expressão SQL do instante do item. */
    abstract protected function timeExpr(): string;

    /** A query base: só linhas DESTE processo. */
    abstract protected function base(TimelineContext $c): Builder;

    /** direction / person / search; devolve false se a combinação não pode dar nada. */
    abstract protected function applyFilters(Builder $q, TimelineQuery $f): void;

    /**
     * @param  Collection<int, \Illuminate\Database\Eloquent\Model>  $rows
     * @return array<int, array<string,mixed>>  itens normalizados + '_at' (Carbon) e '_id'
     */
    abstract protected function toItems(Collection $rows, TimelineContext $c): array;

    /** Os autores internos desta fonte neste processo (id => nome). */
    public function people(TimelineContext $c): array
    {
        return [];
    }

    public function count(TimelineContext $c, TimelineQuery $f): int
    {
        return $this->filtered($c, $f)->count();
    }

    /** @return array<int, array<string,mixed>> */
    public function fetch(TimelineContext $c, TimelineQuery $f, int $limit): array
    {
        $q = $this->filtered($c, $f);

        if ($f->cursor) {
            [$at, $rank, $id] = $f->cursor;
            $t = $this->timeExpr();
            $q->where(function ($w) use ($t, $at, $rank, $id) {
                $w->whereRaw("$t < ?", [$at]);
                if ($this->rank() < $rank) {
                    $w->orWhereRaw("$t = ?", [$at]);
                } elseif ($this->rank() === $rank) {
                    $w->orWhere(fn ($x) => $x->whereRaw("$t = ?", [$at])->where($this->idColumn(), '<', $id));
                }
            });
        }

        $rows = $q->orderByRaw($this->timeExpr() . ' desc')->orderByDesc($this->idColumn())->limit($limit)->get();

        return $this->toItems($rows, $c);
    }

    protected function idColumn(): string
    {
        return 'id';
    }

    protected function filtered(TimelineContext $c, TimelineQuery $f): Builder
    {
        $q = $this->base($c);
        $t = $this->timeExpr();
        // Sem instante não há lugar na ordem nem no cursor.
        $q->whereRaw("$t IS NOT NULL");
        if ($from = $f->fromBound()) {
            $q->whereRaw("$t >= ?", [$from]);
        }
        if ($to = $f->toBound()) {
            $q->whereRaw("$t <= ?", [$to]);
        }
        $this->applyFilters($q, $f);

        return $q;
    }

    /** LIKE seguro: os % e _ escritos pelo utilizador não são curingas. */
    protected static function like(string $term): string
    {
        return '%' . addcslashes($term, '\\%_') . '%';
    }

    protected static function preview(?string $text, int $max = 160): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $text)), $max);
    }

    /** Normaliza o envelope comum; a fonte acrescenta o resto. */
    protected function item(int $id, string $direction, \Carbon\CarbonInterface $at, array $rest): array
    {
        return $rest + [
            'key'          => $this->key() . ':' . $id,
            'id'           => $id,
            'source'       => $this->key(),
            'direction'    => $direction,
            'at'           => $at->toIso8601String(),
            'at_formatted' => $at->format('d-m-Y H:i'),
            'day'          => $at->toDateString(),
            'recipients'   => [],
            'attachments'  => [],
            'status'       => null,
            // LF-1469 (decisão 5): por onde saiu/entrou — {kind, label}; null
            // nas notas (o «Via:» delas já o diz).
            'channel'      => null,
            'meta'         => [],
            '_at'          => $at,
            '_id'          => $id,
        ];
    }
}
