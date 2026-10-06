<?php

namespace App\Support;

use App\Models\Supervision;
use App\Models\User;
use Carbon\Carbon;

/**
 * LF-100342 — quem conta para a «produção de equipa» de uma pessoa.
 *
 * Uma só definição para todos os ecrãs que somam produção de equipa (o
 * separador Equipa dos dashboards, os separadores de ramo do Coordenador, a
 * Análise de Performance e a base «estrutura» do Ranking):
 *
 *     membros da estrutura = a própria pessoa + toda a gente abaixo dela,
 *                            a qualquer profundidade, seja qual for o papel.
 *
 * «Seja qual for o papel» é a decisão da reunião de 25/09: consultores, DE,
 * DDJ e papéis administrativos que estejam ligados à estrutura contam todos.
 * O próprio conta porque é quem administra a estrutura — o mesmo que o rappel
 * de equipa do DE já fazia (TeamDirectorCommission::calculateTotalAPIForRappelInMonth
 * soma os subordinados MAIS o diretor).
 *
 * QUEM É O SUPERIOR DE CADA UM (o «pai efetivo»). Há duas fontes — a tabela
 * `supervisions` (com datas) e `users.supervisor_id` — e a LF-100118 mostrou o
 * que acontece quando se percorrem as duas: a mesma pessoa chega à equipa por
 * dois caminhos e a produção dela entra duas vezes. Aqui cada pessoa tem UM e um
 * só pai:
 *
 *   1. a linha de `supervisions` ativa na data (a mais recente, se houver mais
 *      do que uma), senão
 *   2. `users.supervisor_id`.
 *
 * É a regra que o Ranking já usava (RankingController::orgMaps). Com um só pai
 * por pessoa, a estrutura é uma floresta: nenhuma pessoa pertence a dois ramos
 * e nenhuma é somada duas vezes. As travessias guardam «já visto», por isso um
 * ciclo em `supervisor_id` (LF-100119) nunca pendura o pedido.
 *
 * Tudo em duas consultas (users + supervisions ativas), sem recursão por nó.
 */
final class ProductionStructure
{
    /** [userId => parentId] para as pessoas que têm pai efetivo. */
    private array $parent = [];

    /** [parentId => [childId, …]] — filhos por id crescente. */
    private array $children = [];

    private function __construct(array $parent)
    {
        $this->parent = $parent;

        foreach ($parent as $child => $p) {
            $this->children[$p][] = $child;
        }

        foreach ($this->children as &$ids) {
            sort($ids);
        }
        unset($ids);
    }

    /**
     * A estrutura tal como estava numa data (hoje, por omissão).
     */
    public static function at(?Carbon $date = null): self
    {
        $date = ($date ?? now())->copy()->startOfDay();

        $fromSupervision = [];
        Supervision::query()
            ->select(['id', 'user_id', 'supervisor_id', 'start_date'])
            ->whereDate('start_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $date))
            ->orderBy('start_date', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->each(function ($row) use (&$fromSupervision) {
                // A primeira que aparece é a mais recente.
                $fromSupervision[$row->user_id] ??= (int) $row->supervisor_id;
            });

        $parent = [];
        foreach (User::query()->select(['id', 'supervisor_id'])->get() as $user) {
            $p = $fromSupervision[$user->id] ?? $user->supervisor_id;

            // Quem se supervisiona a si próprio não tem pai: não se pendura
            // debaixo de si mesmo nem fica escondido de quem o vê.
            if ($p !== null && (int) $p !== (int) $user->id) {
                $parent[(int) $user->id] = (int) $p;
            }
        }

        return new self($parent);
    }

    /**
     * A estrutura de hoje, lida uma vez por PEDIDO.
     *
     * Guardada nos atributos do request e não numa propriedade do controller:
     * o Laravel reutiliza a instância do controller entre pedidos no mesmo
     * processo (testes, Octane), e aí uma cópia guardada na instância servia
     * a hierarquia de um pedido anterior.
     */
    public static function forRequest(): self
    {
        $attributes = request()->attributes;
        $cached = $attributes->get(self::class);

        if (!$cached instanceof self) {
            $cached = self::at();
            $attributes->set(self::class, $cached);
        }

        return $cached;
    }

    /** O pai efetivo de uma pessoa, ou null. */
    public function parentOf(int $userId): ?int
    {
        return $this->parent[$userId] ?? null;
    }

    /** [parentId => [childId, …]], a forma que o Ranking consome. */
    public function childrenMap(): array
    {
        return $this->children;
    }

    /** Os diretos de uma pessoa (pai efetivo = ela). */
    public function directReportIds(int $userId): array
    {
        return $this->children[$userId] ?? [];
    }

    /** Toda a gente abaixo de uma pessoa, a qualquer profundidade, SEM ela. */
    public function descendantIds(int $rootId): array
    {
        return array_values(array_diff($this->walk([$rootId]), [$rootId]));
    }

    /**
     * Os membros da estrutura para produção: a pessoa MAIS toda a gente
     * abaixo dela. A função a que todos os ecrãs de produção de equipa chamam.
     */
    public function memberIds(int $rootId): array
    {
        return $this->walk([$rootId]);
    }

    /**
     * Cada raiz com a sua estrutura, sem sobreposição:
     * [rootId => [rootId, …descendentes]].
     *
     * Se uma raiz estiver dentro da estrutura de outra, fica com o seu próprio
     * ramo e sai do da outra — cada pessoa é contada numa raiz só.
     */
    public function branches(array $rootIds): array
    {
        $rootIds = array_values(array_unique(array_map('intval', $rootIds)));
        $owner = array_fill_keys($rootIds, null);
        $branches = [];

        foreach ($rootIds as $id) {
            $owner[$id] = $id;
            $branches[$id] = [$id];
        }

        $frontier = $rootIds;
        while ($frontier) {
            $next = [];
            foreach ($frontier as $id) {
                foreach ($this->children[$id] ?? [] as $child) {
                    if (array_key_exists($child, $owner)) {
                        continue;
                    }
                    $owner[$child] = $owner[$id];
                    $branches[$owner[$id]][] = $child;
                    $next[] = $child;
                }
            }
            $frontier = $next;
        }

        return $branches;
    }

    /** Travessia em largura com «já visto»: as raízes e tudo abaixo delas. */
    private function walk(array $rootIds): array
    {
        $seen = [];
        $queue = array_map('intval', $rootIds);

        while ($queue) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            foreach ($this->children[$id] ?? [] as $child) {
                if (!isset($seen[$child])) {
                    $queue[] = $child;
                }
            }
        }

        return array_keys($seen);
    }
}
