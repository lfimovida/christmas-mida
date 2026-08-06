<?php

namespace App\Http\Controllers;

use App\Models\Funding;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class RankingController extends Controller
{
    private array $monthsPt = [
        1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
        5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
        9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
    ];

    /**
     * Ranking page with two scopes:
     *
     *   - GENERAL ("Geral"): national Top 3 per role (DDJ / DE / Consultores).
     *   - TEAM ("Equipa"): the viewer's chain — everyone in their subtree plus
     *     their superiors shown only at their own national ranking position.
     *
     * Metric per sector:
     *   - insurances: SUM(base_api + complementary_api) over ACTIVE policies, by
     *     start_date. Values are HIDDEN in the UI (names + position only).
     *   - fundings:   SUM(deed_amount) over fundings, by deed_date. Values shown.
     *
     * People with zero production never appear. History ("Ver mais rankings")
     * returns the Top 3 of each of the previous 12 months (loaded on demand).
     */
    public function index(Request $request)
    {
        $sector = $request->input('sector', 'insurances');
        if (!in_array($sector, ['insurances', 'fundings'], true)) {
            $sector = 'insurances';
        }

        $currentYear = Carbon::now()->year;
        $year = (int) $request->input('year', $currentYear);
        if ($year > $currentYear || $year < $currentYear - 4) {
            $year = $currentYear;
        }

        $monthInput = $request->input('month', Carbon::now()->month);
        if ($monthInput === '' || $monthInput === 'all' || !is_numeric($monthInput)) {
            $month = null;
        } else {
            $month = (int) $monthInput;
            if ($month < 1 || $month > 12) {
                $month = null;
            }
        }

        [$dateFrom, $dateTo] = $this->dateRange($year, $month);
        [$childrenByParent] = $this->orgMaps($dateTo);

        $rankingUsers = User::select(['id', 'name', 'email', 'photo', 'agent_code', 'supervisor_id'])
            ->with('roles')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['JuniorDistrictDirector', 'TeamDirector', 'Consultant']))
            ->get();

        // Insurance rankings never expose API values — names + position only.
        $hideValues = $sector === 'insurances';

        // Which production a director is ranked on. "estrutura" is the classic
        // manager ranking and stays the default: a director's place is their
        // team's place. "individual" ranks them on what they sold themselves,
        // which is the basis the dashboard's Pessoal Top 3 uses — that podium
        // links here with basis=individual so the two lists are the same list.
        // Without it a Diretor de Equipa saw himself 3rd on the dashboard and
        // 5th here, with nothing on either screen saying why.
        //
        // Consultores are unaffected: they are never rolled up, so both bases
        // give the same order and the toggle is not offered to them.
        $basis = $request->input('basis') === 'individual' ? 'individual' : 'estrutura';

        $national = $this->nationalRankings($sector, $dateFrom, $dateTo, $childrenByParent, $rankingUsers, $basis);

        // Each viewer only sees the ranking tabs of their OWN role level and below
        // — a DE has no business seeing the DDJ ranking, a Consultant sees only
        // Consultores. Roles above DDJ (CEO, direção, etc.) see everything.
        $viewerRole = $request->user()?->getRoleNames()->first();
        $roleLevel = match ($viewerRole) {
            'Consultant' => 0,
            'TeamDirector' => 1,
            'JuniorDistrictDirector' => 2,
            default => 3,
        };
        $tabLevel = ['consultores' => 0, 'de' => 1, 'ddj' => 2];
        $allowedTabs = array_values(array_filter(
            ['ddj', 'de', 'consultores'],
            fn ($k) => $tabLevel[$k] <= $roleLevel
        ));
        $allowKey = array_flip($allowedTabs);

        // GENERAL — national Top 3 per role.
        $general = array_intersect_key([
            'ddj'         => $this->present(array_slice($national['ddj'], 0, 3), $hideValues),
            'de'          => $this->present(array_slice($national['de'], 0, 3), $hideValues),
            'consultores' => $this->present(array_slice($national['consultores'], 0, 3), $hideValues),
        ], $allowKey);

        // TEAM — national ranking filtered to the viewer's chain (subtree below +
        // superiors above, each at their own national position), self included.
        $visibleIds = $this->visibleIdsFor($request->user(), $childrenByParent);
        $team = [];
        foreach ($allowedTabs as $key) {
            $filtered = array_values(array_filter(
                $national[$key],
                fn ($row) => isset($visibleIds[$row['id']])
            ));
            $team[$key] = $this->present($filtered, $hideValues);
        }

        // HISTORY — Top 3 of the previous 12 months. Loaded on demand (partial
        // reload with only:['history']) so the main view stays light.
        $history = $request->boolean('history')
            ? $this->buildHistory($sector, $year, $month, $rankingUsers, $hideValues, $basis)
            : null;
        if ($history) {
            // Keep only the role tabs the viewer is allowed to see.
            $history = array_map(function ($m) use ($allowedTabs) {
                $keep = ['year' => $m['year'], 'month' => $m['month'], 'label' => $m['label']];
                foreach ($allowedTabs as $k) {
                    $keep[$k] = $m[$k] ?? [];
                }
                return $keep;
            }, $history);
        }

        $years = range($currentYear, $currentYear - 4);

        return Inertia::render('Ranking/Index', [
            'general'     => $general,
            'team'        => $team,
            'history'     => $history,
            'allowedTabs' => $allowedTabs,
            // The TEAM scope is only worth offering to someone who actually has
            // people under them. With an empty subtree it degenerates to the
            // viewer alone (a Consultant) or to nothing at all (Financial
            // Director, Credit Manager and other roles outside the sales
            // hierarchy), so the toggle is hidden rather than showing an empty
            // list. Driven by the org chart, not by role.
            //
            // teamSize feeds the one-line explanation next to the toggle, so it
            // is clear WHY the scope is on offer and what it covers.
            'teamSize' => count($this->collectSubtreeIds($request->user()->id, $childrenByParent)),
            'filters' => [
                'sector'     => $sector,
                'year'       => $year,
                'month'      => $month,
                'hideValues' => $hideValues,
                // Optional deep link from the dashboard Top 3, so the ranking
                // opens on the same role tab the viewer was just looking at.
                'tab'        => in_array($request->input('tab'), $allowedTabs, true)
                    ? $request->input('tab')
                    : null,
                // Which of the two scopes to open on. The Equipa tab of the
                // dashboard links here with scope=equipa so the viewer stays on
                // their own team instead of landing on the national ranking.
                'scope'      => $request->input('scope') === 'equipa' ? 'equipa' : null,
                // Which production directors are ranked on, and whether saying so
                // is worth a control: only the DDJ and DE tabs roll up, so a
                // viewer who can only see Consultores has nothing to switch.
                'basis'          => $basis,
                'basisAvailable' => (bool) array_intersect(['ddj', 'de'], $allowedTabs),
            ],
            'years' => array_values($years),
        ]);
    }

    /**
     * Build a sargable [from, to] date range for the selected period.
     */
    private function dateRange(int $year, ?int $month): array
    {
        if ($month !== null) {
            $from = Carbon::create($year, $month, 1)->startOfDay();
            $to   = $from->copy()->endOfMonth()->endOfDay();
        } else {
            $from = Carbon::create($year, 1,  1)->startOfDay();
            $to   = Carbon::create($year, 12, 31)->endOfDay();
        }
        return [$from, $to];
    }

    /**
     * Children by parent for a reference date, overlaying historical supervision
     * so a user who moved teams shows under the supervisor they had during the
     * period.
     *
     * The reverse map (parentById) went with the upward walk in visibleIdsFor():
     * nothing else ever read it.
     */
    private function orgMaps(Carbon $dateTo): array
    {
        $allUsers = User::select(['id', 'supervisor_id'])->get();

        $historicalParent = Supervision::select(['supervisor_id', 'user_id'])
            ->where('start_date', '<=', $dateTo)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $dateTo))
            ->orderBy('start_date', 'desc')
            ->get()
            ->unique('user_id')
            ->pluck('supervisor_id', 'user_id')
            ->toArray();

        $childrenByParent = [];
        foreach ($allUsers as $u) {
            $parentId = $historicalParent[$u->id] ?? $u->supervisor_id;
            if ($parentId !== null) {
                $childrenByParent[$parentId][] = $u->id;
            }
        }

        return [$childrenByParent];
    }

    /**
     * National ranking per role for a period. DDJ/DE roll up their subtree;
     * Consultants use their own production. Zero-production users are excluded.
     */
    private function nationalRankings(string $sector, Carbon $dateFrom, Carbon $dateTo, array $childrenByParent, $rankingUsers, string $basis = 'estrutura'): array
    {
        $production = $sector === 'fundings'
            ? $this->fundingProduction($dateFrom, $dateTo)
            : $this->insuranceProduction($dateFrom, $dateTo);

        // Only the director tabs roll up; consultores never did, which is why
        // the basis makes no difference to them.
        $rollup = $basis !== 'individual';

        return [
            'ddj'         => $this->buildRanking($rankingUsers, 'JuniorDistrictDirector', $rollup, $production, $childrenByParent),
            'de'          => $this->buildRanking($rankingUsers, 'TeamDirector',           $rollup, $production, $childrenByParent),
            'consultores' => $this->buildRanking($rankingUsers, 'Consultant',             false,   $production, $childrenByParent),
        ];
    }

    /**
     * The set of user ids the viewer may see in the TEAM scope: themselves and
     * their whole subtree, each shown at their own national position. Returned
     * as an [id => true] lookup.
     *
     * It used to walk UP the chain as well and include every superior. Nothing
     * asked for that: the toggle is called "Equipa", the line beside it promised
     * "quem está abaixo de ti", and the project's own model says the ranking
     * scope is the subárvore. The upward walk only surfaced with a broken org
     * chart — consultants supervised by consultants met their own supervisor in
     * a list saying the opposite — so the code was brought in line with the word.
     */
    private function visibleIdsFor($viewer, array $childrenByParent): array
    {
        if (!$viewer) {
            return [];
        }

        $visible = [$viewer->id => true];

        foreach ($this->collectSubtreeIds($viewer->id, $childrenByParent) as $id) {
            $visible[$id] = true;
        }

        return $visible;
    }

    /**
     * Strip the internal drill-down and, for the insurance sector, remove the
     * value so only the name and ranking position reach the client.
     */
    private function present(array $list, bool $hideValues): array
    {
        return array_map(function ($row) use ($hideValues) {
            unset($row['team']);
            if ($hideValues) {
                $row['value'] = null;
            }
            return $row;
        }, $list);
    }

    /**
     * Top 3 per role for each of the previous 12 months, relative to the selected
     * month (or the current month for a full-year view).
     */
    private function buildHistory(string $sector, int $anchorYear, ?int $anchorMonth, $rankingUsers, bool $hideValues, string $basis = 'estrutura'): array
    {
        $anchor = $anchorMonth
            ? Carbon::create($anchorYear, $anchorMonth, 1)
            : Carbon::now()->startOfMonth();

        $out = [];
        for ($i = 1; $i <= 12; $i++) {
            $m = $anchor->copy()->subMonthsNoOverflow($i);
            [$from, $to] = $this->dateRange($m->year, $m->month);
            [$childrenByParent] = $this->orgMaps($to);
            $national = $this->nationalRankings($sector, $from, $to, $childrenByParent, $rankingUsers, $basis);

            $out[] = [
                'year'        => $m->year,
                'month'       => $m->month,
                'label'       => $this->monthsPt[$m->month] . ' ' . $m->year,
                'ddj'         => $this->present(array_slice($national['ddj'], 0, 3), $hideValues),
                'de'          => $this->present(array_slice($national['de'], 0, 3), $hideValues),
                'consultores' => $this->present(array_slice($national['consultores'], 0, 3), $hideValues),
            ];
        }

        return $out;
    }

    /**
     * SUM(base_api + complementary_api) over ACTIVE policies, grouped by user.
     *
     * A policy counts only while it carries no cancel_date. That is the same
     * rule the commission engine, the wallet value and the dashboard counters
     * use, and it has to be applied on top of the status rather than instead of
     * it: only the manual cancellation screen writes policy_status_id, while the
     * monthly Real Vida import writes cancel_date alone, so most cancelled
     * policies still read "ativa".
     *
     * This used to be the two BRANCHES of a when() — status if there was one,
     * cancel_date otherwise — so with the status present the date was never
     * checked and cancelled policies kept counting as production.
     */
    private function insuranceProduction(Carbon $dateFrom, Carbon $dateTo): array
    {
        $activeStatusId = once(fn () => PolicyStatus::where('slug', 'active')->value('id'));

        return Policy::query()
            ->whereNull('cancel_date')
            ->when($activeStatusId, fn ($q) => $q->where('policy_status_id', $activeStatusId))
            ->whereNotNull('user_id')
            ->whereBetween('start_date', [$dateFrom, $dateTo])
            ->selectRaw('user_id, SUM(base_api + complementary_api) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();
    }

    /**
     * SUM(deed_amount) over fundings, grouped by user, for the period.
     */
    private function fundingProduction(Carbon $dateFrom, Carbon $dateTo): array
    {
        return Funding::query()
            ->whereNotNull('user_id')
            ->whereBetween('deed_date', [$dateFrom, $dateTo])
            ->selectRaw('user_id, SUM(deed_amount) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();
    }

    /**
     * Sorted, ranked list of every user holding $roleName. When $rollup is true a
     * user's value is the sum over their whole subtree. Users with zero (or less)
     * production are excluded, so ranks number only real producers.
     */
    private function buildRanking($users, string $roleName, bool $rollup, array $production, array $childrenByParent): array
    {
        $list = [];
        foreach ($users as $u) {
            if (!$u->roles->contains('name', $roleName)) {
                continue;
            }

            $value = $rollup
                ? $this->subtreeSum($u->id, $production, $childrenByParent)
                : (float) ($production[$u->id] ?? 0);
            $value = round($value, 2);

            // Pessoas a zero não aparecem.
            if ($value <= 0) {
                continue;
            }

            $list[] = [
                'id'         => $u->id,
                'name'       => $u->name,
                'email'      => $u->email,
                'avatar'     => $u->photo,
                'agent_code' => $u->agent_code,
                'value'      => $value,
            ];
        }

        usort($list, fn ($a, $b) => $b['value'] <=> $a['value'] ?: $a['name'] <=> $b['name']);

        foreach ($list as $i => &$row) {
            $row['rank'] = $i + 1;
        }
        unset($row);

        return $list;
    }

    /**
     * Sum production across a user's subtree (self + all descendants).
     */
    private function subtreeSum(int $rootId, array $production, array $childrenByParent): float
    {
        $sum   = 0.0;
        $stack = [$rootId];
        $seen  = [];

        while ($stack) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $sum += (float) ($production[$id] ?? 0);

            foreach ($childrenByParent[$id] ?? [] as $childId) {
                if (!isset($seen[$childId])) {
                    $stack[] = $childId;
                }
            }
        }

        return $sum;
    }

    /**
     * Collect every descendant id under $rootId (excludes the root itself).
     */
    private function collectSubtreeIds(int $rootId, array $childrenByParent): array
    {
        $ids   = [];
        $stack = $childrenByParent[$rootId] ?? [];
        $seen  = [$rootId => true];

        while ($stack) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $ids[] = $id;

            foreach ($childrenByParent[$id] ?? [] as $childId) {
                if (!isset($seen[$childId])) {
                    $stack[] = $childId;
                }
            }
        }

        return $ids;
    }
}
