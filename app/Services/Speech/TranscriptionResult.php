<?php

namespace App\Services\Speech;

use SensitiveParameter;

/** O que o fornecedor devolveu, mais o que interessa registar sobre o custo. */
final class TranscriptionResult
{
    public function __construct(
        #[SensitiveParameter] public readonly string $text,
        /** `fast` (transcrição rápida). */
        public readonly string $endpoint,
        public readonly int $httpStatus,
        public readonly int $bytes,
        public readonly ?float $audioSeconds,
        public readonly int $elapsedMs,
    ) {}
}
