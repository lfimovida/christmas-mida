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
    /**
     * National ranking page.
     *
     * Three role rankings (tabs), each filterable by business sector and period:
     *   - DDJ  (JuniorDistrictDirector) — team rollup
     *   - DE   (TeamDirector)           — team rollup
     *   - Consultores (Consultant)      — own production only
     *
     * Metric is value-based per sector:
     *   - insurances: SUM(base_api + complementary_api) over ACTIVE policies, by start_date
     *   - fundings:   SUM(deed_amount) over fundings, by deed_date
     *
     * Period: a full year (month = null) or a single month of that year.
     * Visibility: any authenticated user sees everyone (no role scoping).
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

        // FIX C1: use is_numeric() before casting so 'abc' → null (year view) instead
        // of silently casting to 0, passing the < 1 check, and defaulting to year view
        // without honoring the current-month default.
        $monthInput = $request->input('month', Carbon::now()->month);
        if ($monthInput === '' || $monthInput === 'all' || !is_numeric($monthInput)) {
            $month = null;
        } else {
            $month = (int) $monthInput;
            if ($month < 1 || $month > 12) {
                $month = null;
            }
        }

        // FIX M1: build sargable date-range predicates instead of YEAR()/MONTH() wrappers
        // so MySQL can use a B-tree index on start_date / deed_date.
        [$dateFrom, $dateTo] = $this->dateRange($year, $month);

        $production = $sector === 'fundings'
            ? $this->fundingProduction($dateFrom, $dateTo)
            : $this->insuranceProduction($dateFrom, $dateTo);

        // FIX M2: load only the columns needed for the org-chart map (no roles, no display fields).
        $allUsers = User::select(['id', 'supervisor_id'])->get();

        // FIX M4: overlay historical supervision data for the period's reference date so
        // a consultant who moved teams shows under the correct supervisor, not the current one.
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
            $childrenByParent[$parentId][] = $u->id;
        }

        // FIX M2 (cont.): load only users who hold a ranking role, with only the display
        // columns needed, instead of the full user table.
        $rankingUsers = User::select(['id', 'name', 'email', 'photo', 'agent_code', 'supervisor_id'])
            ->with('roles')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['JuniorDistrictDirector', 'TeamDirector', 'Consultant']))
            ->get();

        // Display map for the drill-down: a leader's subtree can include members
        // of any role, so resolve names/photos for every user (display columns only).
        $displayById = User::select(['id', 'name', 'email', 'photo', 'agent_code'])
            ->get()
            ->keyBy('id');

        $rankings = [
            'ddj'         => $this->buildRanking($rankingUsers, 'JuniorDistrictDirector', true,  $production, $childrenByParent, $displayById),
            'de'          => $this->buildRanking($rankingUsers, 'TeamDirector',           true,  $production, $childrenByParent, $displayById),
            'consultores' => $this->buildRanking($rankingUsers, 'Consultant',             false, $production, $childrenByParent, $displayById),
        ];

        $years = range($currentYear, $currentYear - 4);

        return Inertia::render('Ranking/Index', [
            'rankings' => $rankings,
            'filters'  => [
                'sector' => $sector,
                'year'   => $year,
                'month'  => $month,
            ],
            'years' => array_values($years),
        ]);
    }

    /**
     * Build a sargable [from, to] date range for the selected period.
     * Returning Carbon instances lets whereBetween generate range predicates
     * that MySQL can satisfy with a B-tree index on the date column.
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
     * SUM(base_api + complementary_api) over ACTIVE policies, grouped by user, for the period.
     */
    private function insuranceProduction(Carbon $dateFrom, Carbon $dateTo): array
    {
        // FIX m1: cache the PolicyStatus id for the lifetime of this request so we
        // don't fire an extra query every time insuranceProduction is called.
        $activeStatusId = once(fn () => PolicyStatus::where('slug', 'active')->value('id'));

        return Policy::query()
            ->when(
                $activeStatusId,
                fn ($q) => $q->where('policy_status_id', $activeStatusId),
                fn ($q) => $q->whereNull('cancel_date')
            )
            ->whereNotNull('user_id')
            ->whereBetween('start_date', [$dateFrom, $dateTo])
            ->selectRaw('user_id, SUM(base_api + complementary_api) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();
    }

    /**
     * SUM(deed_amount) over fundings, grouped by user, for the period (by deed_date).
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
     * Build a sorted, ranked list of every user holding $roleName.
     * When $rollup is true, a user's value is the sum over their whole subtree
     * (self + all descendants). Note: subtree rollup intentionally includes any
     * nested DDJ/DE within a parent's subtree, so totals across entries do not
     * partition the full sector production — this is by domain design.
     */
    private function buildRanking($users, string $roleName, bool $rollup, array $production, array $childrenByParent, $displayById): array
    {
        $list = [];
        foreach ($users as $u) {
            if (!$u->roles->contains('name', $roleName)) {
                continue;
            }

            $value = $rollup
                ? $this->subtreeSum($u->id, $production, $childrenByParent)
                : (float) ($production[$u->id] ?? 0);

            $row = [
                'id'         => $u->id,
                'name'       => $u->name,
                'email'      => $u->email,
                'avatar'     => $u->photo,
                'agent_code' => $u->agent_code,
                'value'      => round($value, 2),
            ];

            // Drill-down: for rollup roles (DDJ/DE), attach the leader's whole
            // subtree (flattened — every descendant), each ranked by their own
            // individual production. Lets the UI expand a leader into their team.
            if ($rollup) {
                $row['team'] = $this->buildTeam($u->id, $production, $childrenByParent, $displayById);
            }

            $list[] = $row;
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
     * Iterative DFS with a visited guard so a malformed cycle can't loop forever.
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
     * Flattened, ranked team for a leader: every descendant in their subtree
     * (excluding the leader), each scored by their OWN individual production.
     */
    private function buildTeam(int $leaderId, array $production, array $childrenByParent, $displayById): array
    {
        $team = [];
        foreach ($this->collectSubtreeIds($leaderId, $childrenByParent) as $memberId) {
            $member = $displayById[$memberId] ?? null;
            if (!$member) {
                continue;
            }
            $team[] = [
                'id'         => $member->id,
                'name'       => $member->name,
                'email'      => $member->email,
                'avatar'     => $member->photo,
                'agent_code' => $member->agent_code,
                'value'      => round((float) ($production[$memberId] ?? 0), 2),
            ];
        }

        usort($team, fn ($a, $b) => $b['value'] <=> $a['value'] ?: $a['name'] <=> $b['name']);

        foreach ($team as $i => &$row) {
            $row['rank'] = $i + 1;
        }
        unset($row);

        return $team;
    }

    /**
     * Collect every descendant id under $rootId (excludes the root itself).
     * Iterative DFS with a visited guard so a malformed cycle can't loop forever.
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
