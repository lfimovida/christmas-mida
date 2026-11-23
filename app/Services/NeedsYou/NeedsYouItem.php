<?php

namespace App\Services\NeedsYou;

use Carbon\CarbonInterface;

/**
 * LF-1710 — uma linha do bloco: o que é, porquê, e o botão que abre onde se
 * faz. Imutável; o serviço devolve cópias ao preencher o titular.
 */
final class NeedsYouItem
{
    public const SEVERITY_NORMAL = 'normal';
    public const SEVERITY_LATE = 'late';

    /** Marcador substituído pelo serviço, numa só consulta, pelo nome do titular. */
    public const HOLDER_PLACEHOLDER = '{titular}';

    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly ?string $subtitle,
        public readonly string $actionLabel,
        public readonly string $url,
        public readonly ?CarbonInterface $dueAt = null,
        public readonly string $severity = self::SEVERITY_NORMAL,
        public readonly ?string $subjectType = null,
        public readonly ?int $subjectId = null,
    ) {
    }

    public function needsHolderLabel(): bool
    {
        return str_contains($this->title, self::HOLDER_PLACEHOLDER)
            || str_contains((string) $this->subtitle, self::HOLDER_PLACEHOLDER);
    }

    public function withHolderLabel(string $name): self
    {
        return new self(
            $this->key,
            str_replace(self::HOLDER_PLACEHOLDER, $name, $this->title),
            $this->subtitle === null ? null : str_replace(self::HOLDER_PLACEHOLDER, $name, $this->subtitle),
            $this->actionLabel,
            $this->url,
            $this->dueAt,
            $this->severity,
            $this->subjectType,
            $this->subjectId,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'actionLabel' => $this->actionLabel,
            'url' => $this->url,
            'dueAt' => $this->dueAt?->toIso8601String(),
            'severity' => $this->severity,
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
        ];
    }
}
