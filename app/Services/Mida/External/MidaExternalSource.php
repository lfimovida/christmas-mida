<?php

namespace App\Services\Mida\External;

interface MidaExternalSource
{
    public function key(): string;

    public function institution(): string;

    /** @return list<array<string, mixed>> */
    public function discover(int $limit): array;

    public function downloadPdf(string $url): string;
}
