<?php

namespace App\Services\NeedsYou;

use App\Models\User;
use App\Services\NeedsYou\Contracts\NeedsYouProvider;
use App\Services\NeedsYou\Support\CreditSide;
use App\Support\Features;
use Throwable;

/**
 * LF-1710 — o motor «Precisa de ti»: o que espera por cada pessoa, com um
 * botão que abre onde se faz.
 *
 * for() filtra os fornecedores por appliesTo(), corre collect(), deixa cair os
 * grupos vazios, ordena por priority() e devolve { total, groups }. Um
 * fornecedor nunca rebenta a página: a exceção vai para o GlitchTip
 * (report()) e esse grupo cai, os outros ficam.
 *
 * Desligado (Features::needsYou() false) não corre fornecedor nenhum e
 * devolve um resultado vazio; as páginas iniciais nem chamam (a prop fica
 * ausente), a Mida também não.
 *
 * Sem cache na v1 (§2.4): o cache por omissão é a base de dados, logo uma
 * leitura custa uma consulta na mesma, e um «Precisa de ti» velho depois de a
 * pessoa agir é pior do que 50 ms.
 */
final class NeedsYouService
{
    /** @var list<NeedsYouProvider> */
    private array $providers;

    /** @param  list<NeedsYouProvider>|null  $providers  null = o catálogo de config/needs_you.php */
    public function __construct(?array $providers = null)
    {
        $this->providers = $providers ?? array_map(
            fn (string $class) => app($class),
            (array) config('needs_you.providers', [])
        );
    }

    /** @return list<NeedsYouProvider> */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * @param  list<string>|null  $only  chaves que a página pede; null = todas
     */
    public function for(User $user, ?array $only = null, ?int $limit = null): NeedsYouResult
    {
        if (! Features::needsYou()) {
            return NeedsYouResult::empty();
        }

        $limit ??= max(1, (int) config('needs_you.items_per_group', 3));
        CreditSide::forgetMemo();

        $collected = [];
        foreach ($this->providers as $index => $provider) {
            if ($only !== null && ! in_array($provider->key(), $only, true)) {
                continue;
            }

            try {
                if (! $provider->appliesTo($user)) {
                    continue;
                }
                $group = $provider->collect($user, $limit);
            } catch (Throwable $e) {
                report($e);
                continue;
            }

            if ($group->isEmpty()) {
                continue;
            }

            $collected[] = [$provider->priority(), $index, $group];
        }

        usort($collected, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $groups = $this->dedupe(array_map(fn ($row) => $row[2], $collected));
        $groups = $this->fillHolderLabels($groups);

        return new NeedsYouResult(array_values($groups));
    }

    /**
     * Um registo nunca aparece duas vezes. Os fornecedores de crédito já são
     * disjuntos por construção (listas de etapas); isto é a rede para o caso
     * raro (uma FINE por conferir num processo que também está do lado da GC):
     * fica a primeira ocorrência, por prioridade.
     *
     * @param  list<NeedsYouGroup>  $groups
     * @return list<NeedsYouGroup>
     */
    private function dedupe(array $groups): array
    {
        $seen = [];
        $out = [];
        foreach ($groups as $group) {
            $kept = [];
            $dropped = 0;
            foreach ($group->items as $item) {
                if ($item->subjectType === null || $item->subjectId === null) {
                    $kept[] = $item;
                    continue;
                }
                $id = $item->subjectType . ':' . $item->subjectId;
                if (isset($seen[$id])) {
                    $dropped++;
                    continue;
                }
                $seen[$id] = true;
                $kept[] = $item;
            }
            if ($dropped === 0) {
                $out[] = $group;
                continue;
            }
            $count = max(0, $group->count - $dropped);
            if ($count > 0 && $kept !== []) {
                $out[] = new NeedsYouGroup($group->key, $group->label, $group->mode, $count, $kept, $group->moreUrl);
            }
        }

        return $out;
    }

    /**
     * O nome do titular dos processos de crédito mostrados, numa só consulta
     * para todos os grupos (0 consultas por item).
     *
     * @param  list<NeedsYouGroup>  $groups
     * @return list<NeedsYouGroup>
     */
    private function fillHolderLabels(array $groups): array
    {
        $ids = [];
        foreach ($groups as $group) {
            foreach ($group->items as $item) {
                if ($item->subjectType === CreditSide::SUBJECT_TYPE && $item->subjectId !== null && $item->needsHolderLabel()) {
                    $ids[] = $item->subjectId;
                }
            }
        }
        if ($ids === []) {
            return $groups;
        }

        $labels = CreditSide::holderLabels($ids);

        return array_map(function (NeedsYouGroup $group) use ($labels) {
            return $group->withItems(array_map(function (NeedsYouItem $item) use ($labels) {
                if ($item->subjectType !== CreditSide::SUBJECT_TYPE || ! $item->needsHolderLabel()) {
                    return $item;
                }

                return $item->withHolderLabel($labels[$item->subjectId] ?? CreditSide::HOLDER_FALLBACK);
            }, $group->items));
        }, $groups);
    }
}
