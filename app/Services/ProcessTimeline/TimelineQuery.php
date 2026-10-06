<?php

namespace App\Services\ProcessTimeline;

use Carbon\CarbonImmutable;

/**
 * Os filtros e a página pedidos à timeline (LF-100452). Imutável; construído
 * pelo controlador a partir de um pedido já validado.
 */
final class TimelineQuery
{
    public const DIRECTIONS = ['in', 'out', 'internal'];

    /**
     * @param  array<int,string>  $sources  vazio = todas as fontes permitidas
     * @param  array{0:string,1:int,2:int}|null  $cursor  [instante 'Y-m-d H:i:s', rank da fonte, id] do último item da página anterior
     */
    public function __construct(
        public readonly array $sources = [],
        public readonly ?string $direction = null,
        public readonly ?int $person = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?string $search = null,
        public readonly int $limit = 25,
        public readonly ?array $cursor = null,
    ) {
    }

    public function withoutSources(): self
    {
        return new self([], $this->direction, $this->person, $this->from, $this->to, $this->search, $this->limit, null);
    }

    public function fromBound(): ?string
    {
        return $this->from ? CarbonImmutable::parse($this->from)->startOfDay()->format('Y-m-d H:i:s') : null;
    }

    public function toBound(): ?string
    {
        return $this->to ? CarbonImmutable::parse($this->to)->endOfDay()->format('Y-m-d H:i:s') : null;
    }

    public static function encodeCursor(string $at, int $rank, int $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$at, $rank, $id])), '+/', '-_'), '=');
    }

    /** @return array{0:string,1:int,2:int}|null  null se o cursor não for válido */
    public static function decodeCursor(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($raw, '-_', '+/'), true), true);
        if (! is_array($data) || count($data) !== 3 || ! is_string($data[0]) || ! is_int($data[1]) || ! is_int($data[2])
            || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data[0])) {
            return null;
        }

        return [$data[0], $data[1], $data[2]];
    }
}
