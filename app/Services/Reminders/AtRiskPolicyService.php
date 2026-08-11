<?php

namespace App\Services\Reminders;

use App\Models\RvsSnapshotReceipt;
use App\Models\RvsSync;
use App\Models\User;
use App\Services\Rvs\RvsSnapshotSync;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Real Vida "carteira" dashboard, mirrored from rvs_snapshot_receipts.
 *
 * Counters are receipt-level and always reflect the latest sync, because a sync
 * replaces the snapshot of each report it carries. Two earlier behaviours are
 * deliberately gone:
 *
 *  - counting Policy.current_payment_status, which keeps the WORST status a
 *    policy ever had (a receipt annulled in April still counted in July, which
 *    is how "Canceladas" reached 123 against 32 on the RVS dashboard);
 *  - collapsing "em cobrança" and "em processo de anulação" into one number,
 *    which RVS reports as two separate cards.
 */
class AtRiskPolicyService
{
    /**
     * Policy.current_payment_status values that count as "at risk". Still used
     * by RvsImportService to spot policies that fell into trouble during a
     * commission import — unrelated to the snapshot the cards below read.
     */
    public const AT_RISK_STATUSES = ['some_overdue', 'in_collection'];

    /**
     * The dashboard cards, in the order and wording Real Vida uses, keyed by the
     * report stored on each snapshot row.
     *
     * "Taxa de anulações" is deliberately absent: RVS computes it over a period
     * we cannot reproduce from the exports (their 5,55% matches no ratio of the
     * figures shown), and a number that never agrees is worse than none.
     */
    public const CARDS = [
        'in_collection'        => 'Apólices com recibos em cobrança',
        'overdue'              => 'Apólices com atraso de pagamento',
        'pending_cancellation' => 'Apólices em processo de anulação',
        'paid'                 => 'Recibos cobrados',
        'cancelled'            => 'Recibos anulados',
    ];

    /**
     * The subset a commercial role (consultant, DE, DDJ) is shown.
     *
     * The page is titled "Apólices em Risco de Cancelamento" and these three are
     * the ones that live up to it: one to collect, one to save, one already
     * lost. The two left out are not risk at all —
     *
     *  - "em cobrança" is the ordinary collection cycle: every row carries
     *    days_overdue = 0 and due dates that run into the future. It is the
     *    biggest number on the screen and the least true one;
     *  - "recibos cobrados" is money already in.
     *
     * Both stay for CEO / Direção Financeira, where the five are a mirror of the
     * Real Vida dashboard (same order, same wording, so the screens can be read
     * side by side) and the pair is what gives the collection rate.
     */
    public const RISK_CARDS = ['overdue', 'pending_cancellation', 'cancelled'];

    /** Card the page opens on — inside RISK_CARDS, so it serves every role. */
    public const DEFAULT_CARD = 'overdue';

    /** Consultant-filter sentinel: receipts whose policy we could not match. */
    public const UNASSIGNED = 'none';

    /**
     * Per-card figures: apólices / recibos / valores, plus when each report was
     * last synced and the average collection delay.
     *
     * @param int[]|null    $ownerUserIds  Restrict to these owners' books (null = all).
     * @param string[]|null $reports       Restrict to these reports (null = all five).
     * @return array{cards: array<string,array>, last_sync: string|null, average_collection_days: float|null}
     */
    public function counts(?array $ownerUserIds = null, ?array $reports = null): array
    {
        $rows = $this->scoped($ownerUserIds)
            ->selectRaw('report')
            ->selectRaw('COUNT(DISTINCT policy_number) AS policies')
            ->selectRaw('COUNT(*) AS receipts')
            ->selectRaw('COALESCE(SUM(premium_total), 0) AS amount')
            ->selectRaw('MAX(updated_at) AS synced_at')
            ->selectRaw('MAX(rvs_sync_id) AS sync_id')
            ->groupBy('report')
            ->get()
            ->keyBy('report');

        // Where each report's figures came from. All rows of a report share the
        // sync that wrote them, so one extra lookup covers every card.
        $origins = RvsSync::whereIn('id', $rows->pluck('sync_id')->filter()->all())
            ->pluck('origin', 'id');

        $cards = [];
        $lastSync = null;

        foreach ($this->visibleCards($reports) as $report => $label) {
            $row = $rows->get($report);

            // MAX() inside a selectRaw escapes the model casts and would reach the
            // browser as "2026-07-20 14:33:02" — which Chrome reads as LOCAL time
            // (an hour off, with APP_TIMEZONE=UTC) and Safari cannot read at all,
            // printing "Invalid Date". Normalised to ISO-8601 here.
            $syncedAt = $row?->synced_at ? Carbon::parse($row->synced_at)->toIso8601String() : null;

            $origin = $row?->sync_id ? ($origins[$row->sync_id] ?? null) : null;

            $cards[$report] = [
                'label'     => $label,
                'policies'  => (int) ($row->policies ?? 0),
                'receipts'  => (int) ($row->receipts ?? 0),
                'amount'    => round((float) ($row->amount ?? 0), 2),
                'synced_at' => $syncedAt,
                'origin'    => $origin ? (RvsSnapshotSync::ORIGIN_LABELS[$origin] ?? $origin) : null,
            ];

            if ($syncedAt && (! $lastSync || $syncedAt > $lastSync)) {
                $lastSync = $syncedAt;
            }
        }

        return [
            'cards'     => $cards,
            'last_sync' => $lastSync,
            // Derived from the "cobrados" report: without that card on screen
            // the average has no visible base, so it is not shown either.
            'average_collection_days' => array_key_exists('paid', $cards)
                ? $this->averageCollectionDays($ownerUserIds)
                : null,
        ];
    }

    /**
     * CARDS narrowed to the reports the caller may see, keeping the canonical
     * order. Null means the whole set.
     *
     * @param string[]|null $reports
     * @return array<string,string>
     */
    private function visibleCards(?array $reports): array
    {
        if ($reports === null) {
            return self::CARDS;
        }

        return array_intersect_key(self::CARDS, array_flip($reports));
    }

    /**
     * The reports a viewer may see, given whether they see the whole company.
     *
     * @return string[]
     */
    public static function reportsFor(bool $canSeeAll): array
    {
        return $canSeeAll ? array_keys(self::CARDS) : self::RISK_CARDS;
    }

    /**
     * RVS "Prazo médio de cobrança": days from a receipt's due date to the date
     * it was actually collected. Receipts paid early are dropped so a
     * prepayment cannot mask a late one.
     */
    private function averageCollectionDays(?array $ownerUserIds = null): ?float
    {
        $avg = $this->scoped($ownerUserIds)
            ->where('report', 'paid')
            ->whereNotNull('collection_date')
            ->whereNotNull('due_date')
            ->whereRaw('DATEDIFF(collection_date, due_date) >= 0')
            ->avg(DB::raw('DATEDIFF(collection_date, due_date)'));

        return $avg === null ? null : round((float) $avg, 2);
    }

    /**
     * Snapshot rows visible to the caller. Rows whose policy we could not match
     * have no owner, so they are only ever visible to the whole-company view —
     * otherwise they would silently appear in every consultant's list.
     */
    private function scoped(?array $ownerUserIds = null): Builder
    {
        return RvsSnapshotReceipt::query()
            ->when($ownerUserIds !== null, fn ($q) => $q->whereIn('owner_user_id', $ownerUserIds));
    }

    /**
     * Every consultant with something in ANY of the five reports, plus how many
     * policies each holds across all of them.
     *
     * Built server-side and spanning all reports on purpose: deriving the list
     * from the rows on screen made it change with the selected card, so the same
     * dropdown offered different people depending on where you stood — and a
     * missing name never told you whether that consultant was clean or simply
     * absent from this quadro.
     *
     * The count shown against each name is for the CURRENT card, not the whole
     * snapshot: the dropdown narrows the table below it, so the number has to
     * predict what picking that name will give you. A cross-report total would
     * read as a contradiction — "8 apólices" on the card and "(12)" against a
     * single consultant in it. Zeros are kept so an absent consultant is
     * visibly clean in this quadro rather than merely missing from the list.
     *
     * @param int[]|null    $ownerUserIds
     * @param string[]|null $reports  Restrict to these reports (null = all five),
     *                                so the cross-report total cannot exceed what
     *                                the cards on screen add up to.
     * @return array<int,array{id: string, name: string, policies: int, total: int}>
     */
    public function consultants(?array $ownerUserIds = null, string $card = self::DEFAULT_CARD, ?array $reports = null): array
    {
        if (! array_key_exists($card, self::CARDS)) {
            $card = self::DEFAULT_CARD;
        }

        $rows = $this->scoped($ownerUserIds)
            ->when($reports !== null, fn ($q) => $q->whereIn('report', $reports))
            ->selectRaw('owner_user_id')
            ->selectRaw('COUNT(DISTINCT policy_number) AS total')
            ->selectRaw('COUNT(DISTINCT CASE WHEN report = ? THEN policy_number END) AS policies', [$card])
            ->groupBy('owner_user_id')
            ->get();

        $names = User::whereIn('id', $rows->pluck('owner_user_id')->filter()->all())
            ->pluck('name', 'id');

        $consultants = $rows->filter(fn ($r) => $r->owner_user_id !== null)
            ->map(fn ($r) => [
                'id'       => (string) $r->owner_user_id,
                'name'     => $names[$r->owner_user_id] ?? "#{$r->owner_user_id}",
                'policies' => (int) $r->policies,
                'total'    => (int) $r->total,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        // Policies Real Vida reports that do not exist in the platform have no
        // owner. Without this entry there is no way to reach them at all.
        $unassigned = $rows->first(fn ($r) => $r->owner_user_id === null);
        if ($unassigned) {
            array_unshift($consultants, [
                'id'       => self::UNASSIGNED,
                'name'     => 'Sem consultor atribuído',
                'policies' => (int) $unassigned->policies,
                'total'    => (int) $unassigned->total,
            ]);
        }

        return $consultants;
    }

    /** Narrow to one consultant, or to the policies with no consultant at all. */
    private function applyOwner(Builder $query, ?string $owner): void
    {
        if ($owner === null || $owner === '') {
            return;
        }

        if ($owner === self::UNASSIGNED) {
            $query->whereNull('owner_user_id');
            return;
        }

        $query->where('owner_user_id', (int) $owner);
    }

    /**
     * Policies behind one card, one row per policy, carrying its worst receipt
     * plus the receipt count and amount that make the row add up to the card.
     *
     * @param int[]|null  $ownerUserIds  Restrict to these owners' books (null = all).
     * @param string      $card          One of self::CARDS keys.
     * @param string|null $owner         User id, self::UNASSIGNED, or null for all.
     */
    public function list(?array $ownerUserIds = null, string $card = self::DEFAULT_CARD, ?string $owner = null): Collection
    {
        if (! array_key_exists($card, self::CARDS)) {
            $card = self::DEFAULT_CARD;
        }

        $receipts = $this->scoped($ownerUserIds)
            ->where('report', $card)
            ->tap(fn ($q) => $this->applyOwner($q, $owner))
            ->with('owner:id,name,phone_number')
            ->tap(fn ($q) => $this->orderDeterministically($q))
            ->get();

        return $this->toPolicyRows($receipts);
    }

    /**
     * Order rows so that paging is stable.
     *
     * days_overdue + due_date alone are NOT unique — in "em cobrança" 133
     * receipts share the exact same pair — and MySQL is free to return tied rows
     * in any order. Since every page is a separate query, an unstable order
     * would let a policy show up on two pages, or on none. policy_number and id
     * break every remaining tie.
     */
    private function orderDeterministically(Builder $query): void
    {
        $query->orderByDesc('days_overdue')
            ->orderBy('due_date')
            ->orderBy('policy_number')
            ->orderBy('id');
    }

    /**
     * Search every report at once.
     *
     * Scoping a search to the selected card would fail silently: someone typing
     * a policy number they know nothing about would read "sem apólices nesta
     * categoria" as "this policy is fine", when it may sit in the next card
     * over. A search answers "does this policy have a problem, and which" — so
     * it spans every report the viewer may see, and each row says which one it
     * came from. It cannot span more than that: a search that reached into the
     * two reports a commercial role does not get would put back on screen,
     * one policy at a time, exactly what the cards leave out.
     *
     * @param int[]|null    $ownerUserIds
     * @param string|null   $owner    User id, self::UNASSIGNED, or null for all.
     * @param string[]|null $reports  Restrict to these reports (null = all five).
     * @param bool $byOwnerName  Match the consultant's name too. False for whoever
     *                           only sees their own book: the sole name that could
     *                           match is their own, and the page does not offer
     *                           consultant as something to search by.
     */
    public function search(
        ?array $ownerUserIds,
        string $term,
        ?string $owner = null,
        ?array $reports = null,
        bool $byOwnerName = true,
    ): Collection {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }

        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';

        $receipts = $this->scoped($ownerUserIds)
            ->when($reports !== null, fn ($q) => $q->whereIn('report', $reports))
            ->tap(fn ($q) => $this->applyOwner($q, $owner))
            ->with('owner:id,name,phone_number')
            ->where(function ($q) use ($like, $byOwnerName) {
                $q->where('policy_number', 'like', $like)
                    ->orWhere('holder_name', 'like', $like)
                    ->orWhere('taxpayer_number', 'like', $like)
                    ->when($byOwnerName, fn ($w) => $w->orWhereHas('owner', fn ($o) => $o->where('name', 'like', $like)));
            })
            ->tap(fn ($q) => $this->orderDeterministically($q))
            ->get();

        // A policy can be in more than one report (say, receipts in collection
        // AND a separate one overdue), so each is its own row.
        return $this->toPolicyRows($receipts, groupByReport: true);
    }

    /**
     * Collapse receipts into one row per policy, carrying the worst receipt plus
     * the count and amount that make the row add up to its card.
     *
     * @param Collection<int,RvsSnapshotReceipt> $receipts
     */
    private function toPolicyRows(Collection $receipts, bool $groupByReport = false): Collection
    {
        $key = $groupByReport
            ? fn (RvsSnapshotReceipt $r) => $r->report . '|' . $r->policy_number
            : fn (RvsSnapshotReceipt $r) => $r->policy_number;

        return $receipts->groupBy($key)
            ->map(function (Collection $group) {
                $worst = $group->first();

                return [
                    'policy_id'      => $worst->policy_id,
                    'policy_number'  => $worst->policy_number,
                    'holder_name'    => $worst->holder_name,
                    'nif'            => $worst->taxpayer_number,
                    'owner_user_id'  => $worst->owner_user_id,
                    'owner_name'     => $worst->owner->name ?? null,
                    'owner_phone'    => $worst->owner->phone_number ?? null,
                    'product'        => $worst->product,
                    'report'         => $worst->report,
                    'report_label'   => self::CARDS[$worst->report] ?? $worst->report,
                    'receipts'       => $group->count(),
                    'amount'         => round((float) $group->sum('premium_total'), 2),
                    'days_overdue'   => (int) $worst->days_overdue,
                    'due_date'       => $worst->due_date,
                    'posicao_sdd'    => $worst->posicao_sdd,
                    'situacao'       => $worst->situacao,
                ];
            })
            ->values();
        // No re-sort: the groups already come out by days_overdue DESC, because
        // the query ordered them that way and groupBy preserves arrival order.
        // Sorting again on days_overdue alone would discard the tiebreakers the
        // query establishes — and those are what make paging stable.
    }
}
