<?php

namespace App\Services\Academy\VideoGeneration;

/**
 * O worker dos vídeos não respondeu ou recusou o pedido. A mensagem pode ser
 * mostrada ao staff (nunca leva o token).
 */
class VideoWorkerUnavailable extends \RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Vale a pena repetir mais tarde: rede, 429 e 5xx. Um 4xx é definitivo. */
    public function retryable(): bool
    {
        return $this->httpStatus === 0 || $this->httpStatus === 429 || $this->httpStatus >= 500;
    }
}
