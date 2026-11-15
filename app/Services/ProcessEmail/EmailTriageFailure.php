<?php

namespace App\Services\ProcessEmail;

use RuntimeException;

/**
 * LF-100456 — a 2.ª fase da triagem não deu resposta utilizável. Só uma
 * categoria fixa (e o consumo, quando houve resposta): nunca o assunto, o
 * prompt nem o texto do modelo, para o log não levar dados do email.
 *
 *  - provider_error: o modelo não respondeu (rede, 429, 5xx) — não se guarda
 *    nada e a corrida para; o email volta a ser tentado na próxima.
 *  - invalid_output: respondeu fora do contrato — guarda-se «failed» e o
 *    email não volta ao modelo (custo).
 */
final class EmailTriageFailure extends RuntimeException
{
    /** @param array{prompt_tokens?: int, completion_tokens?: int, model?: string} $usage */
    public function __construct(public readonly string $category, public readonly ?int $status = null, public readonly array $usage = [])
    {
        parent::__construct('Triagem de email falhou: ' . $category);
    }
}
