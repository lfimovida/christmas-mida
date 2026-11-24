<?php

namespace App\Services\NeedsYou;

/**
 * LF-1710 — o que uma página inicial (ou a Mida) recebe: o total para o
 * distintivo e os grupos por prioridade, sem grupos vazios.
 */
final class NeedsYouResult
{
    /** @param  list<NeedsYouGroup>  $groups */
    public function __construct(public readonly array $groups)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function total(): int
    {
        return array_sum(array_map(fn (NeedsYouGroup $g) => $g->count, $this->groups));
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(fn (NeedsYouGroup $g) => $g->key, $this->groups);
    }

    public function group(string $key): ?NeedsYouGroup
    {
        foreach ($this->groups as $group) {
            if ($group->key === $key) {
                return $group;
            }
        }

        return null;
    }

    /** @return array{total: int, groups: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'total' => $this->total(),
            'groups' => array_map(fn (NeedsYouGroup $g) => $g->toArray(), $this->groups),
        ];
    }
}
