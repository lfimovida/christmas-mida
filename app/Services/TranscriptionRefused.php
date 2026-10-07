<?php

namespace App\Services;

use RuntimeException;

/** Um pedido de transcrição que não avança; a mensagem (pt-PT) e o estado HTTP vão para a gestora. */
class TranscriptionRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
