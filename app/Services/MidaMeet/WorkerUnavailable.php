<?php

namespace App\Services\MidaMeet;

use RuntimeException;

/**
 * LF-100512 — o worker falhou ou não está configurado; a mensagem pode ir para
 * o ecrã. `httpStatus` = o código do worker, ou 0 quando não houve resposta
 * (rede, timeout, worker não configurado).
 */
class WorkerUnavailable extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Vale a pena repetir com o mesmo uuid (o worker é idempotente)? */
    public function retryable(): bool
    {
        // 0 = sem resposta (timeout da Recall a 507 incluído), 5xx menos o 502
        // (a Recall recusou: o worker já marcou a reunião `failed`), 429.
        return $this->httpStatus === 0
            || $this->httpStatus === 429
            || ($this->httpStatus >= 500 && $this->httpStatus !== 502);
    }
}
