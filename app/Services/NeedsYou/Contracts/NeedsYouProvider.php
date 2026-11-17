<?php

namespace App\Services\NeedsYou\Contracts;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;

/**
 * LF-1710 — um tipo de item do bloco «Precisa de ti».
 *
 * Cada fornecedor calcula os seus itens a partir do ESTADO atual (nunca de
 * notificações copiadas), para que desapareçam quando o trabalho é feito.
 * Orçamento: ≤ 2 consultas por chamada a collect() (1 contagem + 1 top-N) e
 * 0 por item; o nome do titular dos processos de crédito é resolvido numa só
 * consulta pelo serviço (CreditSide::holderLabels), nunca pelo fornecedor.
 */
interface NeedsYouProvider
{
    /** Uma linha por registo (processo, lead, pessoa) com top-N + contagem. */
    public const MODE_RECORD = 'record';

    /** Uma linha só, com a contagem no texto («11 processos sem gestora»). */
    public const MODE_AGGREGATE = 'aggregate';

    /** snake_case, única: a chave que as páginas iniciais pedem. */
    public function key(): string;

    /** pt-PT, para logs, testes e administração. */
    public function label(): string;

    /** Menor primeiro; empates mantêm a ordem do catálogo. */
    public function priority(): int;

    /** MODE_RECORD ou MODE_AGGREGATE. */
    public function mode(): string;

    /**
     * A regra de visibilidade: papel/capacidade, SEM consulta. Chama o mesmo
     * ajudante que o ecrã de destino usa hoje; a cadeia das capacidades
     * troca-o pela capacidade no PR que converte esse ecrã.
     */
    public function appliesTo(User $user): bool;

    /** Os itens deste utilizador: ≤ $limit linhas e a contagem total. */
    public function collect(User $user, int $limit): NeedsYouGroup;
}
