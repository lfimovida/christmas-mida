<?php

namespace App\Exceptions;

/**
 * A seguradora (Real Vida) recusou uma simulação — respondeu com um erro de
 * validação (HTTP 4xx com códigos por campo) em vez de uma cotação (LF-1153).
 *
 * Leva duas mensagens de propósito:
 *  - `userMessage`    — a frase em pt-PT que o visitante vê (resposta 422);
 *  - `insurerMessage` — o que a API disse mesmo (código, campo, corpo cru),
 *                       só para o log, para o suporte continuar a ver a causa.
 *
 * A mensagem crua NUNCA chega ao browser: antes deste card o `catch` genérico
 * devolvia-a em claro num 500 («API call failed: Erro de validação (código:
 * 1002) - Campo: Birthday»).
 */
class InsurerRejectedSimulationException extends \RuntimeException
{
    public function __construct(
        public readonly string $userMessage,
        public readonly string $insurerMessage,
        public readonly ?string $errorType = null,
        public readonly ?int $insurerStatus = null,
    ) {
        parent::__construct($userMessage);
    }
}
