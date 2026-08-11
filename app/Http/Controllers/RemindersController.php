<?php

namespace App\Http\Controllers;

use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\BirthdayReminderService;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class RemindersController extends Controller
{
    /** Roles that see the whole company book. */
    private const SEE_ALL_ROLES = ['CEO', 'FinancialDirector'];

    public function anniversaries(BirthdayReminderService $service)
    {
        $user = Auth::user();
        [$scope, $canSeeAll, $showOwner] = $this->resolveScope($user);

        $clients = $service->upcoming();
        if (is_array($scope)) {
            $clients = $clients->whereIn('owner_user_id', $scope)->values();
        }

        return Inertia::render('Reminders/Anniversaries', [
            'clients'    => $clients,
            'leadDays'   => (int) config('reminders.birthday.lead_days', 7),
            'windowDays' => (int) config('reminders.birthday.upcoming_window_days', 60),
            'canSeeAll'  => $canSeeAll,
            'showOwner'  => $showOwner,
            // Pre-fill from ?search= (e.g. when opened from a birthday notification,
            // which passes the client NIF to isolate them in the list).
            'initialSearch' => (string) request('search', ''),
        ]);
    }

    public function atRisk(AtRiskPolicyService $service)
    {
        $user = Auth::user();
        [$scope, $canSeeAll, $showOwner] = $this->resolveScope($user);
        $ownerIds = is_array($scope) ? $scope : null;

        // Which of the five reports this viewer gets. CEO / Direção Financeira
        // see all of them (the screen doubles as the Real Vida mirror); everyone
        // else sees only the three that are actually risk — see
        // AtRiskPolicyService::RISK_CARDS. Enforced here rather than by hiding
        // cards in the page, so ?card=paid cannot walk around it.
        $reports = AtRiskPolicyService::reportsFor($canSeeAll);

        // One report at a time: the "Recibos cobrados" table alone reaches ~900
        // policies, so shipping all five would be far too much payload. The
        // frontend switches report with a partial visit (only: ['policies']).
        $card = (string) request('card', AtRiskPolicyService::DEFAULT_CARD);
        if (! in_array($card, $reports, true)) {
            $card = AtRiskPolicyService::DEFAULT_CARD;
        }

        // A search spans all five reports: whoever looks a policy up does not
        // know which report holds it — if they did, they would not be searching.
        $search = trim((string) request('search', ''));

        // Consultant filter: a user id, 'none' for the policies RVS reports that
        // do not exist in the platform, or empty for everyone.
        $owner = trim((string) request('owner', ''));

        // Memoised and lazy: the cards are not part of partial visits (paging,
        // searching, filtering), and without the closure they were computed —
        // scanning the whole table — only for Inertia to discard them.
        $summary = null;
        $counts = function () use (&$summary, $service, $ownerIds, $reports) {
            return $summary ??= $service->counts($ownerIds, $reports);
        };

        return Inertia::render('Reminders/AtRisk', [
            'policies'   => fn () => $this->paginate(
                $search !== ''
                    ? $service->search($ownerIds, $search, $owner, $reports, $showOwner)
                    : $service->list($ownerIds, $card, $owner)
            ),
            'cards'       => fn () => $counts()['cards'],
            'lastSync'    => fn () => $counts()['last_sync'],
            'avgDays'     => fn () => $counts()['average_collection_days'],
            'activeCard'  => $card,
            'search'      => $search,
            'owner'       => $owner,
            'consultants' => fn () => $service->consultants($ownerIds, $card, $reports),
            'canSeeAll'   => $canSeeAll,
            'showOwner'   => $showOwner,
        ]);
    }

    /** Rows per page on "Apólices em Risco". */
    private const AT_RISK_PER_PAGE = 50;

    /**
     * Slice one page out of the already-aggregated rows.
     *
     * The aggregation (one row per policy, with its receipt count and amount)
     * has to happen over the whole report before any slicing, otherwise the
     * totals per row would only reflect the page. The set is small enough
     * (~1900 receipts at most) that building it and slicing in PHP is cheap —
     * what this saves is the payload and the DOM: the "em cobrança" report was
     * shipping 1197 rows to the browser on every visit.
     *
     * @param \Illuminate\Support\Collection $rows
     */
    private function paginate($rows): array
    {
        $page = max(1, (int) request('page', 1));
        $total = $rows->count();
        $lastPage = max(1, (int) ceil($total / self::AT_RISK_PER_PAGE));
        $page = min($page, $lastPage);

        return [
            'data'         => $rows->forPage($page, self::AT_RISK_PER_PAGE)->values(),
            'current_page' => $page,
            'last_page'    => $lastPage,
            'per_page'     => self::AT_RISK_PER_PAGE,
            'total'        => $total,
        ];
    }

    /**
     * Visible-owner scope for the current user:
     *   - CEO / FinancialDirector -> whole company ('all')
     *   - DE / DDJ (has a team)    -> own book + team (subtree user ids)
     *   - Consultant (no team)     -> own book only
     *
     * showOwner is true when the user sees more than just their own book, so the
     * page shows the "Consultor" column to tell whose client/policy it is.
     *
     * @return array{0: string|int[], 1: bool, 2: bool}  [scope, canSeeAll, showOwner]
     */
    private function resolveScope($user): array
    {
        if ($user->hasAnyRole(self::SEE_ALL_ROLES)) {
            return ['all', true, true];
        }

        $ids = $user->getTeamMembers()->pluck('id')->toArray();
        $ids[] = $user->id;
        $ids = array_values(array_unique($ids));

        return [$ids, false, count($ids) > 1];
    }
}
