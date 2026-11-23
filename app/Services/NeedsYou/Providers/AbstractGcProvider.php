<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use App\Support\ProcessManagementAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * LF-1710 — «A bola está do teu lado»: os cinco fornecedores da Gestora de
 * Crédito (#5–#9). A regra de entrada é a do ecrã de validação de documentos
 * (ProcessManagementAccess::offersDocumentReview; na cadeia das capacidades,
 * `processos.equipa_credito`); as linhas são SEMPRE as atribuídas a ela
 * (credit_manager_id = me), por isso o CEO, que também entra, nunca recebe um
 * processo que não é a bola dele.
 *
 * Duas consultas no máximo: a contagem e as top-N linhas; zero se a pessoa não
 * gere nenhum processo vivo (CreditSide::managesLiveProcesses, uma consulta
 * partilhada pelos cinco).
 */
abstract class AbstractGcProvider extends AbstractProvider
{
    public function appliesTo(User $user): bool
    {
        return ProcessManagementAccess::offersDocumentReview($user);
    }

    /** Os processos vivos atribuídos a esta gestora. */
    protected function managed(User $user): Builder
    {
        return CreditSide::liveQuery()->where('proposals.credit_manager_id', $user->id);
    }

    /** A consulta deste fornecedor (sobre managed()). */
    abstract protected function query(User $user): Builder;

    /** A coluna de ordenação (o mais antigo primeiro). */
    abstract protected function orderBy(): string;

    /** As colunas de que item() precisa. */
    abstract protected function columns(): array;

    abstract protected function item(object $row): NeedsYouItem;

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        if (! CreditSide::managesLiveProcesses($user)) {
            return $this->empty();
        }

        $query = $this->query($user);
        $count = (int) (clone $query)->count();
        if ($count < 1) {
            return $this->empty();
        }

        // addSelect, não get($colunas): #6 e #7 já puseram uma subconsulta no
        // select (banco da FINE, data do rascunho) e get($colunas) apagava-a.
        $rows = $query->addSelect($this->columns())
            ->orderBy($this->orderBy())->orderBy('proposals.id')
            ->limit($limit)
            ->get();

        return $this->group($count, $rows->map(fn ($row) => $this->item($row))->all(), route('processes'));
    }

    protected function processUrl(object $row): string
    {
        $key = ($row->number !== null && $row->number !== '') ? (string) $row->number : (string) $row->id;

        return route('process.detail', ['processId' => $key]);
    }

}
