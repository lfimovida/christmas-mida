<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;

/**
 * LF-289 — o DE e o DDJ da cadeia de supervisores do consultor responsável, para
 * o cartão «Superior Hierárquico» dos detalhes de processo (crédito e imobiliário).
 */
trait ResolvesStructureHeads
{
    /**
     * LF-289 — o DE (TeamDirector) e o DDJ (JuniorDistrictDirector) mais próximos
     * na cadeia de supervisores do consultor responsável. Sobe de supervisor em
     * supervisor com conjunto de visitados e limite de profundidade (uma cadeia
     * com ciclo não pode prender o pedido). Cada chave só existe quando essa
     * pessoa existe na cadeia.
     *
     * @return array{team_director?: array, district_director?: array}
     */
    private function resolveStructureHeads(?User $base): array
    {
        $heads = [];
        $visited = [];
        $current = $base?->supervisor_id ? User::find($base->supervisor_id) : null;
        for ($depth = 0; $current && $depth < 25 && !in_array($current->id, $visited, true); $depth++) {
            $visited[] = $current->id;
            $role = $current->getRoleNames()->first();
            $key = match ($role) {
                'TeamDirector' => 'team_director',
                'JuniorDistrictDirector' => 'district_director',
                default => null,
            };
            if ($key && !isset($heads[$key])) {
                $heads[$key] = [
                    'id' => $current->id,
                    'name' => $current->name,
                    'email' => $current->email,
                    'phone' => $current->phone_number,
                ];
            }
            $current = $current->supervisor_id ? User::find($current->supervisor_id) : null;
        }

        return $heads;
    }
}
