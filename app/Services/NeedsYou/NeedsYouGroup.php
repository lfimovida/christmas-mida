<?php

namespace App\Services\NeedsYou;

/**
 * LF-1710 — o resultado de um fornecedor: a contagem total e as ≤ N linhas
 * que a página mostra («+ N» liga a moreUrl).
 */
final class NeedsYouGroup
{
    /**
     * @param  list<NeedsYouItem>  $items
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $mode,
        public readonly int $count,
        public readonly array $items,
        public readonly ?string $moreUrl = null,
    ) {
    }

    public static function empty(string $key, string $label, string $mode): self
    {
        return new self($key, $label, $mode, 0, [], null);
    }

    public function isEmpty(): bool
    {
        return $this->count < 1 || $this->items === [];
    }

    /** @param  list<NeedsYouItem>  $items */
    public function withItems(array $items): self
    {
        return new self($this->key, $this->label, $this->mode, $this->count, $items, $this->moreUrl);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'mode' => $this->mode,
            'count' => $this->count,
            'items' => array_map(fn (NeedsYouItem $item) => $item->toArray(), $this->items),
            'moreUrl' => $this->moreUrl,
        ];
    }
}
