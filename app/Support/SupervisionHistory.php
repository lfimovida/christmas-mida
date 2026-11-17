<?php

namespace App\Support;

use App\Models\Supervision;
use App\Models\User;
use Carbon\Carbon;

/**
 * Mudar o superior de uma pessoa: `users.supervisor_id` E o histórico em
 * `supervisions`, sempre os dois.
 *
 * LF-1394 — o arrastar do organograma só escrevia `users.supervisor_id`. Como a
 * ProductionStructure lê primeiro a linha de `supervisions` aberta (e só depois
 * `supervisor_id`), quem tinha uma linha aberta continuava a contar para a
 * produção de equipa do superior ANTIGO depois de arrastado (medido na
 * origin/main de 01/11: supervisor_id = novo, ProductionStructure::parentOf =
 * antigo). A ficha (StaffController) já escrevia os dois; agora a ficha, o
 * organograma e as alterações em massa passam todos por aqui.
 */
final class SupervisionHistory
{
    /**
     * Fecha o período aberto e abre um novo — só quando o superior muda de
     * facto.
     *
     * A ficha manda sempre o superior atual, por isso uma gravação sem relação
     * (o «Acesso a seguros», um IBAN) fechava o período aberto e abria outro
     * igual: o histórico ficava cheio de linhas «Anterior» do mesmo dia que não
     * registam mudança nenhuma.
     *
     * LF-1397 — superior retirado: o período aberto fecha também. NULL → NULL
     * não mexe na tabela.
     */
    public static function record(User $user, $supervisorId): void
    {
        $existingSupervision = Supervision::where('user_id', $user->id)
            ->whereNull('end_date')
            ->first();

        if (!$supervisorId) {
            $existingSupervision?->update(['end_date' => Carbon::now()]);
            return;
        }

        if ($existingSupervision && (int) $existingSupervision->supervisor_id === (int) $supervisorId) {
            return;
        }

        if ($existingSupervision) {
            $existingSupervision->update(['end_date' => Carbon::now()]);
        }

        Supervision::create([
            'user_id' => $user->id,
            'supervisor_id' => $supervisorId,
            'start_date' => Carbon::now(),
            'end_date' => null,
        ]);
    }

    /** Muda o superior: histórico + `users.supervisor_id`. */
    public static function assign(User $user, ?int $supervisorId): void
    {
        self::record($user, $supervisorId);

        $user->supervisor_id = $supervisorId;
        $user->save();
    }

    /**
     * Todos os ids abaixo de $rootId na árvore de `supervisor_id`, a qualquer
     * profundidade. Guarda os já vistos: um ciclo nos dados não pendura.
     *
     * @return int[]
     */
    public static function descendantIds(int $rootId): array
    {
        $childrenByParent = [];
        foreach (User::query()->select('id', 'supervisor_id')->get() as $u) {
            $childrenByParent[$u->supervisor_id][] = $u->id;
        }

        $descendants = [];
        $stack = [$rootId];
        while ($stack) {
            $current = array_pop($stack);
            foreach ($childrenByParent[$current] ?? [] as $childId) {
                if (!isset($descendants[$childId])) {
                    $descendants[$childId] = true;
                    $stack[] = $childId;
                }
            }
        }

        return array_map('intval', array_keys($descendants));
    }
}
