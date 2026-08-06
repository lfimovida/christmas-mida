<?php

namespace App\Services;

use App\Models\User;

/**
 * Names a set of people that a list has been narrowed to.
 *
 * A dashboard counter can link to a list scoped to several people at once (the
 * Equipa tab reports on the viewer's direct subordinates). Saying "a equipa"
 * there is ambiguous — to a Diretor de Distrito Júnior the "equipa" is three
 * Diretores de Equipa, not consultants — and it clashes with the page's own
 * "Todos os Consultores" control.
 *
 * So the narrowing says what those people ARE: "3 diretores de equipa". The
 * label is built from the ids the query actually used, never from text in the
 * query string, so it cannot be spoofed into announcing something the list did
 * not filter on.
 */
class TeamFilterLabel
{
    /** Job titles in the plural, lowercase: they read inside a sentence. */
    private const PLURAL = [
        'Consultant' => ['consultor', 'consultores'],
        'TeamDirector' => ['diretor de equipa', 'diretores de equipa'],
        'JuniorDistrictDirector' => ['diretor distrital júnior', 'diretores distritais júnior'],
        'Coordinator' => ['coordenador', 'coordenadores'],
        'NationalCoordinator' => ['coordenador nacional', 'coordenadores nacionais'],
        'OperationsDirector' => ['diretor de operações', 'diretores de operações'],
        'Trainee' => ['estagiário', 'estagiários'],
    ];

    /**
     * The job title in the plural, for naming a group of people in a sentence
     * ("os diretores de equipa"). Null for a role with no entry.
     */
    public static function noun(?string $role, int $count = 2): ?string
    {
        if (!$role || !isset(self::PLURAL[$role])) {
            return null;
        }

        return self::PLURAL[$role][$count === 1 ? 0 : 1];
    }

    /**
     * @param array|null $userIds  everyone the list was narrowed to.
     * @param array|null $rootIds  the people that set grew from, when it grew:
     *        the carousel entries on the Equipa tab. Naming the roots keeps the
     *        label readable ("3 diretores de equipa" rather than "11 pessoas")
     *        and lets the note say whether their teams came along.
     *
     * @return array{label: string, names: array<string>, note: string|null}|null
     *         null when there is nothing to describe.
     */
    public static function for(?array $userIds, ?array $rootIds = null): ?array
    {
        if (empty($userIds)) {
            return null;
        }

        // Roots only mean something while they are part of what was counted; a
        // stale or hand-typed team_roots is ignored rather than trusted.
        $roots = array_values(array_intersect($rootIds ?? [], $userIds));
        $includesTeams = $roots && count($roots) < count($userIds);
        $describe = $roots ?: $userIds;

        $users = User::with('roles')
            ->whereIn('id', $describe)
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($users->isEmpty()) {
            return null;
        }

        $count = $users->count();
        $roles = $users->map(fn (User $u) => $u->roles->first()?->name)->unique()->filter();

        // One shared job title reads best. A mixed set falls back to "pessoas",
        // which is vague but never wrong.
        $noun = $roles->count() === 1 && isset(self::PLURAL[$roles->first()])
            ? self::PLURAL[$roles->first()][$count === 1 ? 0 : 1]
            : ($count === 1 ? 'pessoa' : 'pessoas');

        // Naming directors leaves the reader guessing whether their teams came
        // along, so the answer is spelled out — and only when they actually have
        // someone under them. A list of consultants needs no such line.
        $haveStructure = $includesTeams || User::whereIn('supervisor_id', $describe)->exists();

        $note = null;
        if ($haveStructure) {
            $note = $includesTeams
                ? ($count === 1 ? 'Inclui a respetiva equipa.' : 'Inclui as respetivas equipas.')
                : ($count === 1 ? 'Não inclui a respetiva equipa.' : 'Não inclui as respetivas equipas.');
        }

        return [
            'label' => "{$count} {$noun}",
            'names' => $users->pluck('name')->all(),
            'note' => $note,
        ];
    }
}
