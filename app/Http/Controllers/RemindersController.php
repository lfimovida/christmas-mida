<?php

namespace App\Http\Controllers;

use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\BirthdayReminderService;
use App\Services\Reminders\ClientContactVisibility;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class RemindersController extends Controller
{
    public function anniversaries(BirthdayReminderService $service)
    {
        $user = Auth::user();
        [$scope, $canSeeAll, $showOwner] = AtRiskPolicyService::scopeFor($user);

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
        [$scope, $canSeeAll, $showOwner] = AtRiskPolicyService::scopeFor($user);
        $ownerIds = is_array($scope) ? $scope : null;
        // LF-100307 — as linhas trazem o contacto do cliente só quando há razão
        // para ligar, ou quando o papel de quem vê já o dá (ClientContactVisibility).
        $service = $service->forViewer($user);

        // Every viewer gets the five reports (decision of 11/8, reverting the
        // three-card cut for commercial roles): the screen mirrors the Real Vida
        // dashboard for everyone, scoped to the book the viewer may see.

        // One report at a time: the "Recibos cobrados" table alone reaches ~900
        // policies, so shipping all five would be far too much payload. The
        // frontend switches report with a partial visit (only: ['policies']).
        $card = (string) request('card', AtRiskPolicyService::DEFAULT_CARD);
        if (! array_key_exists($card, AtRiskPolicyService::CARDS)) {
            $card = AtRiskPolicyService::DEFAULT_CARD;
        }

        // A search spans all five reports: whoever looks a policy up does not
        // know which report holds it — if they did, they would not be searching.
        $search = trim((string) request('search', ''));

        // Consultant filter: a user id, 'none' for the policies RVS reports that
        // do not exist in the platform, or empty for everyone.
        $owner = trim((string) request('owner', ''));

        // Priority filter (from the Cobranças dashboard cards). Only meaningful
        // on the "overdue" report; anywhere else it is silently dropped so a
        // stale URL cannot filter a card whose days_overdue are all zero.
        $priority = (string) request('priority', '');
        if ($card !== 'overdue' || ! in_array($priority, AtRiskPolicyService::PRIORITY_LEVELS, true)) {
            $priority = '';
        }

        // Memoised and lazy: the cards are not part of partial visits (paging,
        // searching, filtering), and without the closure they were computed —
        // scanning the whole table — only for Inertia to discard them.
        $summary = null;
        $counts = function () use (&$summary, $service, $ownerIds) {
            return $summary ??= $service->counts($ownerIds);
        };

        return Inertia::render('Reminders/AtRisk', [
            'policies'   => fn () => $this->paginate(
                $search !== ''
                    ? $service->search($ownerIds, $search, $owner, null, $showOwner)
                    : $service->list($ownerIds, $card, $owner, $priority ?: null)
            ),
            'cards'       => fn () => $counts()['cards'],
            'lastSync'    => fn () => $counts()['last_sync'],
            'avgDays'     => fn () => $counts()['average_collection_days'],
            'activeCard'  => $card,
            'search'      => $search,
            'owner'       => $owner,
            'priority'    => $priority,
            'consultants' => fn () => $service->consultants($ownerIds, $card),
            'canSeeAll'   => $canSeeAll,
            'showOwner'   => $showOwner,
            // Shortcut to the RVS sync page for whoever finds the data stale.
            // Gated by the same roles as the rvs.sync route (CEO/FD) — showing
            // it to anyone else would link straight into a 403.
            'canSync'     => $user->hasAnyRole(AtRiskPolicyService::SEE_ALL_ROLES),
            // LF-100324 — o cargo não vê o cliente (as linhas vêm sem nome, NIF
            // nem contacto): a página diz isso em vez de «só com atraso».
            'clientDataHidden' => ClientContactVisibility::hidesClientIdentity($user),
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

}
