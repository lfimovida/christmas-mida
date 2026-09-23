<?php

namespace App\Exceptions;

/**
 * A seguradora (Real Vida) não respondeu a uma cotação: ligação recusada,
 * timeout, ou um HTTP 5xx vindo dela (LOW-3 da revisão do #337).
 *
 * Distingue-se de propósito de um erro NOSSO: os dois dão o mesmo 503 ao
 * visitante, mas só o nosso vai para o GlitchTip/Sentry (`report()`). Uma
 * avaria do fornecedor não é um bug nosso, e como cada simulação falhada
 * gerava um evento, uma noite de indisponibilidade da Real Vida — houve duas
 * em três dias — enchia o GlitchTip de ruído que ninguém pode corrigir. Fica
 * no laravel.log, que é onde o suporte a procura; o alarme dedicado é o
 * LF-100261 (aviso no Discord).
 */
class InsurerUnavailableException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $insurerStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
