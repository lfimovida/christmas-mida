<?php

namespace App\Http\Controllers;

use App\Models\Funding;
use App\Models\Policy;
use App\Models\PolicyStatus;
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
        // Clamp to the selectable range (current year .. current year - 4); an
        // out-of-range or non-numeric year (e.g. "abc" -> 0) falls back to current.
        if ($year > $currentYear || $year < $currentYear - 4) {
            $year = $currentYear;
        }

        // Default to the current month; '' / 'all' explicitly mean the whole year.
        $monthInput = $request->input('month', Carbon::now()->month);
        $month = ($monthInput === '' || $monthInput === 'all')
            ? null
            : (int) $monthInput;
        if ($month !== null && ($month < 1 || $month > 12)) {
            $month = null;
        }

        // Per-user production for the selected sector + period: [user_id => total].
        $production = $sector === 'fundings'
            ? $this->fundingProduction($year, $month)
            : $this->insuranceProduction($year, $month);

        // Load the full user set once and index parent -> children for subtree rollups.
        $users = User::with('roles')->get();
        $childrenByParent = [];
        foreach ($users as $u) {
            $childrenByParent[$u->supervisor_id][] = $u->id;
        }

        $rankings = [
            'ddj' => $this->buildRanking($users, 'JuniorDistrictDirector', true, $production, $childrenByParent),
            'de' => $this->buildRanking($users, 'TeamDirector', true, $production, $childrenByParent),
            'consultores' => $this->buildRanking($users, 'Consultant', false, $production, $childrenByParent),
        ];

        $years = range($currentYear, $currentYear - 4);

        return Inertia::render('Ranking/Index', [
            'rankings' => $rankings,
            'filters' => [
                'sector' => $sector,
                'year' => $year,
                'month' => $month,
            ],
            'years' => array_values($years),
        ]);
    }

    /**
     * SUM(base_api + complementary_api) over ACTIVE policies, grouped by user, for the period.
     */
    private function insuranceProduction(int $year, ?int $month): array
    {
        $activeStatusId = PolicyStatus::where('slug', 'active')->value('id');

        return Policy::query()
            // Exclude cancelled production. Prefer the explicit "active" status; if
            // that lookup ever fails, fall back to cancel_date IS NULL (the domain's
            // own definition of active, see Policy::isActive()) so cancelled policies
            // are never silently counted.
            ->when(
                $activeStatusId,
                fn ($q) => $q->where('policy_status_id', $activeStatusId),
                fn ($q) => $q->whereNull('cancel_date')
            )
            ->whereNotNull('user_id')
            ->whereYear('start_date', $year)
            ->when($month, fn ($q) => $q->whereMonth('start_date', $month))
            ->selectRaw('user_id, SUM(base_api + complementary_api) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();
    }

    /**
     * SUM(deed_amount) over fundings, grouped by user, for the period (by deed_date).
     */
    private function fundingProduction(int $year, ?int $month): array
    {
        return Funding::query()
            ->whereNotNull('user_id')
            ->whereYear('deed_date', $year)
            ->when($month, fn ($q) => $q->whereMonth('deed_date', $month))
            ->selectRaw('user_id, SUM(deed_amount) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();
    }

    /**
     * Build a sorted, ranked list of every user holding $roleName.
     * When $rollup is true, a user's value is the sum over their whole subtree
     * (self + all descendants); otherwise just their own production.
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

            $list[] = [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar' => $u->photo,
                'agent_code' => $u->agent_code,
                'value' => round($value, 2),
            ];
        }

        usort($list, fn ($a, $b) => $b['value'] <=> $a['value']);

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
        $sum = 0.0;
        $stack = [$rootId];
        $seen = [];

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
}
