<?php

namespace App\Exceptions;

/**
 * A seguradora respondeu a uma cotação com um HTTP que não é sucesso, e o
 * CÓDIGO importa para decidir o que fazer com ele.
 *
 * Existe por causa do simulador Vida Habitação: o `RealVidaHabitacaoSimulator`
 * é SOAP e embrulhava tudo em `\Exception` com a mensagem como única pista, o
 * que obrigava quem chamava a classificar por prefixo de texto — frágil, e com
 * um ramo que nem sequer era alcançável (revisão do #337). Levando o estado
 * HTTP, o VH classifica pelo mesmo critério dos outros três simuladores:
 *  - 400/422 → recusa de campo, vira 422 em português para o visitante;
 *  - 401 ou 5xx → seguradora indisponível (503, fora do GlitchTip);
 *  - tudo o resto (404, 405, 429…) → bug NOSSO, reportado.
 *
 * ESTENDE `\Exception`, NÃO `\RuntimeException`, e isso é carregado:
 * `ProcessManagementController::quoteLifeInsurance()` separa de propósito
 * `catch (\RuntimeException)` — as NOSSAS frases em pt-PT, que podem ir para o
 * ecrã da Gestora de Crédito — de `catch (\Throwable)`, que recebe um texto
 * fixo porque a mensagem pode trazer coisas do segurador. Como esta mensagem é
 * técnica e em inglês («VH API call failed: HTTP 500»), tem de cair no segundo
 * ramo, como caía a `\Exception` que esta classe substituiu. Dois testes em
 * `QuoteLifeInsuranceTest` prendem-no: mudar a classe-base põe-nos vermelhos.
 */
class InsurerHttpException extends \Exception
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
