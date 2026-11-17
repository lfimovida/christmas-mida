<?php

namespace App\Services\Reminders;

use App\Models\RvsSnapshotReceipt;
use App\Models\RvsSync;
use App\Models\User;
use App\Services\Rvs\RvsSnapshotSync;
use App\Support\ClientIdentityScrubber;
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

    /** Card the page opens on. */
    public const DEFAULT_CARD = 'overdue';

    /**
     * Priority levels over the "overdue" report, worst first. The bucket of a
     * policy is decided by its most overdue receipt — see priorityBucket().
     */
    public const PRIORITY_LEVELS = ['very_high', 'high', 'medium', 'low'];

    /** Roles that see the whole company book; everyone else sees their own. */
    public const SEE_ALL_ROLES = ['CEO', 'FinancialDirector'];

    /** Consultant-filter sentinel: receipts whose policy we could not match. */
    public const UNASSIGNED = 'none';

    /**
     * Quem está a ver as linhas — decide, com ClientContactVisibility, se o
     * contacto do cliente segue (LF-100307). Sem viewer aplica-se a regra
     * estrita: só apólices com razão para ligar.
     */
    private ?User $viewer = null;

    /** Uma cópia do serviço que devolve as linhas como as vê este utilizador. */
    public function forViewer(?User $viewer): static
    {
        $copy = clone $this;
        $copy->viewer = $viewer;

        return $copy;
    }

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
     * Visible-owner scope for a viewer:
     *   - CEO / FinancialDirector -> whole company ('all')
     *   - DE / DDJ (has a team)    -> own book + team (subtree user ids)
     *   - Consultant (no team)     -> own book only
     *
     * showOwner is true when the user sees more than just their own book, so
     * pages show the "Consultor" column to tell whose client/policy it is.
     *
     * Shared by the reminders pages and the Cobranças dashboard tab — both read
     * the same snapshot, so their numbers must come from the same scope.
     *
     * @return array{0: string|int[], 1: bool, 2: bool}  [scope, canSeeAll, showOwner]
     */
    public static function scopeFor(User $user): array
    {
        if ($user->hasAnyRole(self::SEE_ALL_ROLES)) {
            return ['all', true, true];
        }

        // LF-100264: as Cobranças e as páginas de lembretes são VER — a equipa
        // de ver (um Diretor de Equipa: a estrutura toda, como o DDJ).
        $ids = $user->getTeamViewScope()->pluck('id')->toArray();
        $ids[] = $user->id;
        $ids = array_values(array_unique($ids));

        return [$ids, false, count($ids) > 1];
    }

    /**
     * Policies of the "overdue" report bucketed by how late their worst receipt
     * is: 30-day steps up to "very_high" past 90 days. Only that report carries
     * a meaningful days_overdue (in_collection rows are all 0), so priority is
     * defined over it alone.
     *
     * @param int[]|null $ownerUserIds  Restrict to these owners' books (null = all).
     * @return array{very_high: int, high: int, medium: int, low: int}
     */
    public function overduePriorities(?array $ownerUserIds = null): array
    {
        $days = $this->scoped($ownerUserIds)
            ->where('report', 'overdue')
            ->selectRaw('policy_number, MAX(days_overdue) AS days_overdue')
            ->groupBy('policy_number')
            ->pluck('days_overdue');

        $buckets = array_fill_keys(self::PRIORITY_LEVELS, 0);

        foreach ($days as $value) {
            $buckets[self::priorityBucket((int) $value)]++;
        }

        return $buckets;
    }

    /**
     * 30-day steps: low 1–30, medium 31–60, high 61–90, very_high past 90.
     * The single definition shared by the dashboard counts and the list
     * filter, so a card always opens exactly the policies it counted.
     */
    public static function priorityBucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue > 90 => 'very_high',
            $daysOverdue > 60 => 'high',
            $daysOverdue > 30 => 'medium',
            default           => 'low',
        };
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
     * @param string|null $priority      One of self::PRIORITY_LEVELS; only honoured on
     *                                   the "overdue" card, where days_overdue means
     *                                   something. Filters the aggregated policy rows
     *                                   (bucket of the worst receipt), matching how
     *                                   overduePriorities() counted them.
     */
    public function list(?array $ownerUserIds = null, string $card = self::DEFAULT_CARD, ?string $owner = null, ?string $priority = null): Collection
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

        $rows = $this->toPolicyRows($receipts);

        // After aggregation, not before: filtering receipts by days_overdue
        // would drop a policy's milder receipts and understate its row.
        if ($card === 'overdue' && in_array($priority, self::PRIORITY_LEVELS, true)) {
            $rows = $rows
                ->filter(fn (array $row) => self::priorityBucket($row['days_overdue']) === $priority)
                ->values();
        }

        return $rows;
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
     * came from.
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

        // LF-100324 — quem não vê o cliente também não pesquisa por ele: um NIF
        // ou um nome que devolve linhas confirma quem é o tomador tão bem como
        // mostrá-lo (o mesmo que ProposalsController faz à pesquisa da lista).
        // LF-100353 — salvo na carteira própria: um Coordenador dono da apólice
        // vê o tomador, por isso também o pesquisa — mas só nas linhas dele.
        $byClient = ! ClientContactVisibility::hidesClientIdentity($this->viewer);
        $ownId = $this->viewer?->id;

        $receipts = $this->scoped($ownerUserIds)
            ->when($reports !== null, fn ($q) => $q->whereIn('report', $reports))
            ->tap(fn ($q) => $this->applyOwner($q, $owner))
            ->with('owner:id,name,phone_number')
            ->where(function ($q) use ($like, $byOwnerName, $byClient, $ownId) {
                $q->where('policy_number', 'like', $like)
                    ->when($byClient, fn ($w) => $w
                        ->orWhere('holder_name', 'like', $like)
                        ->orWhere('taxpayer_number', 'like', $like))
                    ->when(! $byClient && $ownId !== null, fn ($w) => $w
                        ->orWhere(fn ($own) => $own
                            ->where('owner_user_id', $ownId)
                            ->where(fn ($c) => $c
                                ->where('holder_name', 'like', $like)
                                ->orWhere('taxpayer_number', 'like', $like))))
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

        // The RVS export has no phone: resolve the client's contact from the
        // in-app policyholders, once for the whole batch.
        $contacts = ClientContactResolver::for(
            $receipts->pluck('taxpayer_number'),
            $receipts->pluck('policy_id'),
        );

        // LF-100307 — o telefone só segue quando há razão para ligar (atraso,
        // em anulação, recibo anulado — deste relatório ou de outro qualquer da
        // mesma apólice) ou quando o papel de quem vê já o dá.
        $visibility = ClientContactVisibility::for(
            $receipts->pluck('policy_id'),
            $receipts->pluck('policy_number'),
        );
        $viewer = $this->viewer;
        // LF-100324 — os Coordenadores não veem o cliente: a linha sai sem
        // nome nem NIF do tomador, pela mesma limpeza que o detalhe da apólice
        // e a lista de propostas lhes aplicam. No payload e não no JSX: o que
        // o browser recebe é o que conta.
        // LF-100353 — linha a linha, pelo dono: as apólices da carteira do
        // próprio Coordenador saem com o nome (a mesma função do sino).
        return $receipts->groupBy($key)
            ->map(function (Collection $group) use ($contacts, $visibility, $viewer) {
                $worst = $group->first();
                $contact = $contacts->contact($worst->taxpayer_number, $worst->policy_id, $worst->holder_name);
                $showsContact = $visibility->allows($viewer, $worst->policy_id, $worst->policy_number, $worst->report);

                $row = [
                    'policy_id'      => $worst->policy_id,
                    'policy_number'  => $worst->policy_number,
                    'holder_name'    => $worst->holder_name,
                    'client_name'    => $contact['name'],
                    'client_phone'   => $showsContact ? $contact['phone'] : null,
                    // Distingue «escondido pela regra» de «não há telefone».
                    'client_contact_withheld' => ! $showsContact,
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
                    'entity_mb'      => $worst->entity_mb,
                    'reference_mb'   => $worst->reference_mb,
                    'situacao'       => $worst->situacao,
                ];

                $hidesClient = ClientContactVisibility::hidesClientIdentityOf($viewer, $worst->owner_user_id);
                // Diz à página que ESTA linha vem sem o cliente (a carteira
                // própria de um Coordenador vem com ele).
                $row['client_identity_hidden'] = $hidesClient;

                return $hidesClient ? ClientIdentityScrubber::withoutClientIdentity($row) : $row;
            })
            ->values();
        // No re-sort: the groups already come out by days_overdue DESC, because
        // the query ordered them that way and groupBy preserves arrival order.
        // Sorting again on days_overdue alone would discard the tiebreakers the
        // query establishes — and those are what make paging stable.
    }
}
