<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DashboardAccess;
use App\Models\CommissionSetting;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\Proposal;
use App\Models\CommissionPolicy;
use App\Models\CommissionReceipt;
use App\Models\ProposalStatus;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\Role;
use App\Models\CommissionStatus;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\User;
use App\Support\ProductionStructure;
use App\Support\ProductionScope;
use App\Models\ConsultantContract;
use Illuminate\Support\Collection;
use App\Support\VisibilityScope;
use App\Models\PolicyPayment;
use App\Models\SalaryPayment;
use App\Models\Commission;
use App\Models\CancellationDebtBalance;
use App\Services\Reminders\AtRiskPolicyService;
use App\Support\Features;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Carbon\Carbon;


class DashboardController extends Controller
{
    /**
     * Credit proposals keep their real lifecycle in `proposals.stage`.
     * `proposal_status_id` stopped being maintained somewhere in the workflow —
     * 120 of the 136 credit proposals sit on "funding-pending-validation"
     * regardless of where they actually are — so counting by status reported
     * discontinued processes as pending. The FINANCIAMENTOS counters read
     * `stage` instead.
     *
     * The three "did not go through" outcomes get a counter each rather than one
     * combined figure. A single counter labelled "Descontinuados" that also held
     * cancellations and RGPD refusals used a word the process area gives a
     * narrower meaning, and could not link anywhere without under-showing: each
     * of the three has its own page, no page holds all three.
     *
     * DROPPED is still derived from the parts, so DEEDED + DROPPED + the rest
     * keep covering 100% of the proposals and none disappears from the dashboard.
     */
    private const FUNDING_STAGE_DISCONTINUED = 'Descontinuado';
    private const FUNDING_STAGE_CANCELLED = 'Cancelado';
    private const FUNDING_STAGE_RGPD_REFUSED = 'Recusado RGPD';

    private const FUNDING_STAGES_DEEDED = ['Escriturado'];
    private const FUNDING_STAGES_DROPPED = [
        self::FUNDING_STAGE_DISCONTINUED,
        self::FUNDING_STAGE_CANCELLED,
        self::FUNDING_STAGE_RGPD_REFUSED,
    ];
    private const FUNDING_STAGES_SCHEDULED = ['Escrituras Agendada'];

    /**
     * Apply the [start, end] filter written by a dashboard DateRangePicker,
     * which puts "{prefix}_start_date" / "{prefix}_end_date" in the query
     * string.
     *
     * With no parameters the CURRENT MONTH is applied, matching what the picker
     * displays when untouched. Leaving the query unfiltered here would make the
     * counter show an all-time total right next to a chip announcing this
     * month — the number and its label have to agree.
     */
    private function applyDateRange($query, string $column, string $prefix)
    {
        $start = request()->get("{$prefix}_start_date");
        $end   = request()->get("{$prefix}_end_date");

        // A block with its own range always wins. Otherwise the page-level
        // scope decides: "period=all" removes the bounds, anything else keeps
        // the current-month default.
        if (!$start && !$end && request()->get('period') === 'all') {
            return $query;
        }

        return $query
            ->whereDate($column, '>=', $start ?: now()->startOfMonth()->toDateString())
            ->whereDate($column, '<=', $end ?: now()->endOfMonth()->toDateString());
    }

    /**
     * Credit proposals attributed to these people: the ones they are Responsável
     * for, plus the ones they submitted that nobody was made responsible for.
     *
     * Same attribution the credit pages use — consultantGrouping() groups by
     * `assigned_id ?? creator_id` and showByIssuer() filters the same way — so a
     * dashboard counter and that page's consultant filter cannot disagree about
     * whose process it is. Counting by creator alone put 7 processes on the wrong
     * person.
     */
    private function creditProposalsFor(array $userIds, ?int $fundingSectorId)
    {
        return Proposal::where('business_sector_id', $fundingSectorId ?? 0)
            ->where(function ($q) use ($userIds) {
                $q->whereIn('assigned_id', $userIds)
                  ->orWhere(fn ($sub) => $sub->whereNull('assigned_id')->whereIn('creator_id', $userIds));
            });
    }

    /**
     * Deeded processes with no Funding row yet.
     *
     * Registering the deed is a separate step: the credit team moves the process
     * to "Escriturado", and the Direção Financeira then records the number, date,
     * amount and producer on /financeira/escriturados, which is what creates the
     * Funding. Between the two, the process is genuinely deeded but its amount is
     * unknown to the system — so it counts under "Escriturados" and cannot count
     * under "Efetuadas" or on the production chart.
     *
     * Same definition as FinancialEscrituradosController::index(), so the number
     * shown here matches the queue that screen offers.
     */
    private function deededAwaitingRegistration(callable $freshProposalsQuery, string $prefix): int
    {
        // Takes a factory rather than a query: cloning would not protect the
        // caller here, because `clone` on an Eloquent relation is shallow and
        // leaves the underlying builder shared.
        //
        // Dated by `escriturado_at`, not created_at: these ARE deeds, they just
        // have no Funding row yet, so the deed date the block filters "Efetuadas"
        // by does not exist for them. escriturado_at is the closest the system
        // has to when the deed happened, and it is the same date the completed
        // process list groups its month folders by.
        return $this->applyDateRange(
            $freshProposalsQuery()
                ->whereIn('stage', self::FUNDING_STAGES_DEEDED)
                ->whereNotIn('id', Funding::whereNotNull('proposal_id')->select('proposal_id')),
            'escriturado_at',
            $prefix
        )->count();
    }

    /**
     * Where the "Por registar" counter points, or null when the viewer cannot
     * go there. The registration queue is the Direção Financeira's own screen
     * (FinancialEscrituradosController aborts 403 for anyone else), so for a
     * consultant the figure is information without a destination — the same
     * position "Efetuadas" is in.
     */
    private function registrationQueueRoute(): ?string
    {
        return Auth::user()?->hasAnyRole(['FinancialDirector', 'CEO'])
            ? route('financial.escriturados')
            : null;
    }

    /**
     * First day of the 12 rolling months the funding target is measured over
     * (LF-1390): the day after this date one year ago. NoOverflow so that
     * 29/02 counts from 01/03 of the year before, not from 02/03.
     */
    public static function fundingTargetWindowStart(): Carbon
    {
        return now()->startOfDay()->subYearNoOverflow()->addDay();
    }

    /**
     * [Ponto 118] O pódio dos seguros: as $limit pessoas destes papéis com mais
     * API (base + complementar) em apólices ativas iniciadas na janela. A MESMA
     * consulta do separador Pessoal (index) e do «Top 3» da página inicial 2.0
     * do CEO (LF-1687), para os dois ecrãs nunca discordarem.
     *
     * @param  list<string>  $roles
     * @return list<array{name: string, value: float, avatar: mixed}>
     */
    public static function topSellersByApi(array $roles, Carbon $from, Carbon $to, ?int $activeStatusId, int $limit = 3): array
    {
        return User::select('users.name', 'users.photo', DB::raw('SUM(policies.base_api + policies.complementary_api) as total_api'))
            ->whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
            ->join('policies', 'users.id', '=', 'policies.user_id')
            ->where('policies.policy_status_id', $activeStatusId ?? 0)
            ->whereNull('policies.cancel_date')
            ->whereBetween('policies.start_date', [$from, $to])
            ->groupBy('users.id', 'users.name', 'users.photo')
            ->orderByDesc('total_api')
            ->limit($limit)
            ->get()
            ->map(fn ($u) => ['name' => $u->name, 'value' => round($u->total_api, 2), 'avatar' => $u->photo])
            ->values()
            ->toArray();
    }

    public function index()
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // Special case: CreditManager should always redirect to credit dashboard
        if ($user_role === 'CreditManager') {
            return redirect()->intended(route('dashboard.credit'));
        }

        // LF-1376 (proposta): com a flag ligada a Financeira aterra no «Fecho
        // do mês». Com a flag desligada continua a valer config('lf.role_reference'),
        // que a manda para «Pagamentos».
        if ($this->financialTabsReorganised($user_role)) {
            return redirect()->intended(route('dashboard.close'));
        }

        $roles_reference_map = config('lf.role_reference');

        $role_reference = $roles_reference_map[$user_role] ?? '';
        // Only redirect if role_reference is not empty and not 'people'
        if (!empty($role_reference) && $role_reference != 'people') {
            $target_route = "dashboard." . $role_reference;
            return redirect()->intended(route($target_route));
        }
        // If role_reference is empty, continue to render the default dashboard

        // Get API values
        $currentValueAPI = $user->visiblePolicies()
            ->whereNull('cancel_date')
            ->sum(DB::raw('base_api + complementary_api'));

        // Always the Consultant line, whatever the viewer's role.
        //
        // "Desbloqueio de Carteira" holds two different mechanisms in one list.
        // The Consultant row is the PERSONAL threshold: ConsultantWalletUnlock
        // measures the person's own policies against it and writes
        // wallet_unlocked — the very flag this bar announces. Every row above it
        // is the TEAM threshold: TeamDirectorWalletUnlock measures the
        // SUBORDINATES' policies against the TeamDirector row and writes
        // team_wallet_unlocked, a different field with no bar of its own yet.
        //
        // Pointing this bar at the viewer's own role line put a personal figure
        // against a team target: a Diretor de Equipa read "Carteira Desbloqueada"
        // over a bar at 35 396 / 55 000, and a DDJ over 883 / 75 000. The rows
        // above Consultant are read by no unlock service at all —
        // WalletUnlockVerifier::supportsRole() knows only these two.
        //
        // A per-user override (users.wallet_personal_unlock_threshold) still wins,
        // which is why $user is passed: the bar must show the same target the
        // unlock is actually measured against.
        $personalWalletThresholdRole = 'Consultant';
        // $user is passed so a per-user threshold (users.wallet_personal_unlock_threshold)
        // is honoured here too — the wallet unlock services already honour it, and
        // the bar must show the same target the unlock is actually measured against.
        $maxValueAPI = CommissionSetting::getWalletUnlockThreshold($personalWalletThresholdRole, null, $user);

        // Get Funding values
        //
        // Measured over the last 12 rolling months, not the calendar year
        // (André's decision of 21/09/2026, LF-1390): a deed counts for exactly
        // one year after its date, so in September the deeds of last November
        // still count and the bar does not drop to zero every 1 January. The
        // window is [today minus one year, exclusive; open-ended]: 29/09/2026
        // counts from 30/09/2025. The target it is measured against is the
        // same 12-month amount (commission_settings funding_target /
        // annual_amount, resolved by getFundingAnnualTarget). Deeds only exist
        // once the Direção Financeira registers them, so "por registar"
        // processes do not count. This bar is the Pessoal tab of every role
        // that is not redirected above (role_reference 'people', '' or absent).
        $fundingTargetFrom = self::fundingTargetWindowStart();
        $currentValueFunding = $user->fundings()
            ->where('deed_date', '>=', $fundingTargetFrom->toDateString())
            ->sum('deed_amount');
        $maxValueFunding = CommissionSetting::getFundingAnnualTarget($user_role);

        // Get Policy Statuses
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();

        // A policy is cancelled when it carries a cancel_date, NOT when its
        // policy_status_id says so. Only the manual cancellation screen writes
        // that status; the monthly Real Vida import writes cancel_date alone, so
        // 72 of the 115 cancelled policies still read "ativa". cancel_date is
        // also the field the commission engine, the API bar and the production
        // chart use — policy_status_id appears nowhere in app/Services/Commissions.
        $aprovadasCount = $this->applyDateRange(
            $user->policies()
                ->where('policy_status_id', $activeStatus->id ?? 0)
                ->whereNull('cancel_date'),
            'start_date',
            'policies'
        )->count();

        // Filtered by when they were cancelled, not by when they started — that
        // is the number that matters for a period.
        $canceladasCount = $this->applyDateRange(
            $user->policies()->whereNotNull('cancel_date'),
            'cancel_date',
            'policies'
        )->count();

        // Get Proposal Statuses
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $fundingSector = BusinessSector::where('slug', 'fundings')->first();

        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();
        $pendingStatuses = ProposalStatus::insurancePendingIds();

        // Get user's insurance proposals counts (filtered by the "Propostas"
        // date picker of the SEGUROS column; proposals have no business date of
        // their own, so submission date is used)
        $negadasCount = $this->applyDateRange(
            $user->proposals()
                ->where('business_sector_id', $insuranceSector->id ?? 0)
                ->where('proposal_status_id', $refusedStatus->id ?? 0),
            'created_at',
            'insurance_proposals'
        )->count();

        // Date-filtered like every other counter in the block. It used to be
        // the exception — "pendente is a state, not an event" — but a block
        // headed by a date picker whose counters do not all obey it makes the
        // header lie about half of what is under it. Whoever wants every open
        // proposal regardless of month has "Desde sempre" to say so, which is
        // the same answer the old behaviour gave silently. Decided 10 Aug.
        $pendentesInsuranceCount = $this->applyDateRange(
            $user->proposals()
                ->where('business_sector_id', $insuranceSector->id ?? 0)
                ->whereIn('proposal_status_id', $pendingStatuses),
            'created_at',
            'insurance_proposals'
        )->count();

        // Get user's funding counts (filtered by the "Escrituras" date picker)
        $efetuadasCount = $this->applyDateRange(
            $user->fundings(),
            'deed_date',
            'fundings'
        )->count();

        // Scheduled deeds are still proposals, so they have no deed_date yet —
        // filter them by submission date.
        $agendadasCount = $this->applyDateRange(
            $this->creditProposalsFor([$user->id], $fundingSector->id ?? null)
                ->whereIn('stage', self::FUNDING_STAGES_SCHEDULED),
            'created_at',
            'fundings'
        )->count();

        // Deeded processes still waiting for the Direção Financeira to register
        // the deed on /financeira/escriturados — that step is what creates the
        // Funding row with its date and amount.
        //
        // Until it happens, "Escriturados" counts the process while "Efetuadas"
        // and the production chart cannot, because the amount is not yet known.
        $aguardamRegistoCount = $this->deededAwaitingRegistration(
            fn () => $this->creditProposalsFor([$user->id], $fundingSector->id ?? null),
            'fundings'
        );

        // "Intermediação" block, filtered by its own date picker. Together the
        // three counters cover every credit proposal — see FUNDING_STAGES_*.
        $escrituradosCount = $this->applyDateRange(
            $this->creditProposalsFor([$user->id], $fundingSector->id ?? null)
                ->whereIn('stage', self::FUNDING_STAGES_DEEDED),
            'created_at',
            'funding_proposals'
        )->count();

        // One counter per end state, so each can link to the page of the same
        // name instead of one figure pointing at a list that shows less.
        $droppedCount = fn (string $stage) => $this->applyDateRange(
            $this->creditProposalsFor([$user->id], $fundingSector->id ?? null)
                ->where('stage', $stage),
            'created_at',
            'funding_proposals'
        )->count();

        $descontinuadosCount = $droppedCount(self::FUNDING_STAGE_DISCONTINUED);
        $canceladosCount = $droppedCount(self::FUNDING_STAGE_CANCELLED);
        $recusadosRgpdCount = $droppedCount(self::FUNDING_STAGE_RGPD_REFUSED);

        // Anything not closed is still in flight — including stages added later
        // and rows with no stage yet, so nothing can silently disappear.
        $closedStages = array_merge(self::FUNDING_STAGES_DEEDED, self::FUNDING_STAGES_DROPPED);
        // Date-filtered like the four counters beside it — see the insurance
        // "Pendentes" above for why the exception was dropped.
        $pendentesFundingCount = $this->applyDateRange(
            $this->creditProposalsFor([$user->id], $fundingSector->id ?? null)
                ->where(fn ($q) => $q->whereNotIn('stage', $closedStages)->orWhereNull('stage')),
            'created_at',
            'funding_proposals'
        )->count();

        // [Ponto 118] Os rankings (Top 3) da dashboard são relativos ao MÊS ANTERIOR.
        $prevMonthStart = now()->subMonthNoOverflow()->startOfMonth();
        $prevMonthEnd   = now()->subMonthNoOverflow()->endOfMonth();

        // The Top 3 compares the viewer against their OWN role level, the way
        // RankingController already does. Back-office (credit managers,
        // administrative coordinators, direction) never appears: they are
        // attached to policies/fundings because they PROCESS them, not because
        // they sold them.
        //
        // The fourth element says whether the peer group is one whose members can
        // have people under them. This podium always ranks on a person's OWN
        // sales (the join below is on policies.user_id), while the ranking page
        // defaults to "estrutura" for the director tabs — so for a director the
        // two screens legitimately disagree, and the podium has to say which
        // basis it is on. Consultants are never summed, so for them the
        // distinction names a difference that cannot exist.
        [$topRoles, $topScopeLabel, $topRankingTab, $topBasisMatters] = match ($user_role) {
            'Consultant'             => [['Consultant'], 'Consultores', 'consultores', false],
            'TeamDirector'           => [['TeamDirector'], 'Diretores de Equipa', 'de', true],
            'JuniorDistrictDirector' => [['JuniorDistrictDirector'], 'Diretores de Distrito Júnior', 'ddj', true],
            default                  => [
                ['JuniorDistrictDirector', 'TeamDirector', 'Consultant'],
                'Toda a rede comercial',
                'consultores',
                true,
            ],
        };

        $salesOnly = fn ($query) => $query->whereHas(
            'roles',
            fn ($q) => $q->whereIn('name', $topRoles)
        );

        // Get top workers for Seguros (Insurance) - by API value (mês anterior)
        $topWorkersSeguros = self::topSellersByApi($topRoles, $prevMonthStart, $prevMonthEnd, $activeStatus->id ?? null);

        // Get top workers for Financiamentos (Funding) - by deed_amount (mês anterior)
        $topWorkersFinanciamentos = $salesOnly(
            User::select('users.name', 'users.photo', DB::raw('SUM(fundings.deed_amount) as total_amount'))
                ->join('fundings', 'users.id', '=', 'fundings.user_id')
                ->whereBetween('fundings.deed_date', [$prevMonthStart, $prevMonthEnd])
        )
            ->groupBy('users.id', 'users.name', 'users.photo')
            ->orderByDesc('total_amount')
            ->limit(3)
            ->get()
            ->map(fn($u) => ['name' => $u->name, 'value' => round($u->total_amount, 2), 'avatar' => $u->photo])
            ->values()
            ->toArray();

        // Get production data for charts
        // Get date range filters from request for production charts
        $productionYearlyYear = request()->get('production_yearly_year', now()->year);
        // The insurance and funding yearly charts each own their own year, so
        // changing one does not silently re-fetch the other behind an unchanged
        // selector.
        $productionFundingYearlyYear = request()->get('production_funding_yearly_year', now()->year);
        $productionMonthlyMonth = request()->get('production_monthly_month', now()->month);
        $productionMonthlyYear = request()->get('production_monthly_year', now()->year);

        // Insurance: Yearly production (monthly totals for selected year)
        $yearlyProductionInsurance = $user->policies()
            ->where('policy_status_id', $activeStatus->id ?? 0)
            ->whereNull('cancel_date')
            ->whereYear('start_date', $productionYearlyYear)
            ->selectRaw('MONTH(start_date) as month, SUM(base_api + complementary_api) as total_api')
            ->groupBy(DB::raw('MONTH(start_date)'))
            ->pluck('total_api', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $yearlyProductionInsuranceArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $yearlyProductionInsuranceArray[] = round($yearlyProductionInsurance[$i] ?? 0, 2);
        }

        // Insurance: Get production data for charts - monthly (by day for selected month)
        // Get number of days in selected month
        $daysInSelectedMonth = Carbon::create($productionMonthlyYear, $productionMonthlyMonth, 1)->daysInMonth;
        $monthlyProductionInsurance = [];

        // Get policies by day for selected month
        $dailyProductionInsurance = $user->policies()
            ->where('policy_status_id', $activeStatus->id ?? 0)
            ->whereNull('cancel_date')
            ->whereYear('start_date', $productionMonthlyYear)
            ->whereMonth('start_date', $productionMonthlyMonth)
            ->selectRaw('DAY(start_date) as day, SUM(base_api + complementary_api) as total_api')
            ->groupBy(DB::raw('DAY(start_date)'))
            ->pluck('total_api', 'day')
            ->toArray();

        // Fill array with 0 for missing days (up to days in selected month)
        for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
            $monthlyProductionInsurance[] = round($dailyProductionInsurance[$i] ?? 0, 2);
        }

        // Funding: Yearly production (monthly totals for selected year)
        $yearlyProductionFunding = $user->fundings()
            ->whereYear('deed_date', $productionFundingYearlyYear)
            ->selectRaw('MONTH(deed_date) as month, SUM(deed_amount) as total_amount')
            ->groupBy(DB::raw('MONTH(deed_date)'))
            ->pluck('total_amount', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $yearlyProductionFundingArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $yearlyProductionFundingArray[] = round($yearlyProductionFunding[$i] ?? 0, 2);
        }

        // Funding: Get production data for charts - monthly (by day for selected month)
        $monthlyProductionFunding = [];

        // Get fundings by day for selected month
        $dailyProductionFunding = $user->fundings()
            ->whereYear('deed_date', $productionMonthlyYear)
            ->whereMonth('deed_date', $productionMonthlyMonth)
            ->selectRaw('DAY(deed_date) as day, SUM(deed_amount) as total_amount')
            ->groupBy(DB::raw('DAY(deed_date)'))
            ->pluck('total_amount', 'day')
            ->toArray();

        // Fill array with 0 for missing days (up to days in selected month)
        for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
            $monthlyProductionFunding[] = round($dailyProductionFunding[$i] ?? 0, 2);
        }

        $resultados = [
            'api' => [
                'current' => $currentValueAPI,
                'max' => $maxValueAPI,
                'wallet_unlocked' => $user->wallet_unlocked ?? false,
                'team_wallet_unlocked' => $user->team_wallet_unlocked ?? false,
            ],
            'funding' => [
                'current' => round($currentValueFunding, 2),
                'max' => $maxValueFunding,
                // First day of the 12-month window, so the ⓘ can name it.
                'from' => $fundingTargetFrom->toDateString(),
            ],
            // The lists these counters open show a director their whole team by
            // default, so a personal count of 5 landed on a list of 6. Passing
            // the viewer narrows the list to exactly what was counted.
            'viewer_id' => $user->id,
            'policies' => [
                'aprovadas' => $aprovadasCount,
                'canceladas' => $canceladasCount,
                // So each counter can open the list already filtered to the very
                // status it counted, instead of dropping the user on the lot.
                'active_status_id' => $activeStatus->id ?? null,
                'cancelled_status_id' => $cancelledStatus->id ?? null,
            ],
            'proposals_insurance' => [
                'negadas' => $negadasCount,
                'pendentes' => $pendentesInsuranceCount,
                // "Pendentes" spans several statuses and the list filters by a
                // single one, so only "Negadas" can be carried across.
                'refused_status_id' => $refusedStatus->id ?? null,
            ],
            'fundings' => [
                'efetuadas' => $efetuadasCount,
                'agendadas' => $agendadasCount,
                // Deeded but not yet registered by the Direção Financeira; explains
                // why they count under Escriturados but not here.
                'aguardam_registo' => $aguardamRegistoCount,
                'aguardam_registo_route' => $this->registrationQueueRoute(),
            ],
            'proposals_funding' => [
                'escriturados' => $escrituradosCount,
                'descontinuados' => $descontinuadosCount,
                'cancelados' => $canceladosCount,
                'recusados_rgpd' => $recusadosRgpdCount,
                'pendentes' => $pendentesFundingCount
            ],
            'topWorkers' => [
                'seguros' => $topWorkersSeguros,
                'financiamentos' => $topWorkersFinanciamentos,
                // Who the viewer is being compared against, and which ranking
                // tab "Ver mais rankings" should open.
                'scope_label' => $topScopeLabel,
                'ranking_tab' => $topRankingTab,
                // Whether saying "produção individual" tells the reader anything
                // — see the match above.
                'basis_matters' => $topBasisMatters,
            ],
            'production' => [
                'insurance' => [
                    'yearly' => $yearlyProductionInsuranceArray,
                    'monthly' => $monthlyProductionInsurance
                ],
                'funding' => [
                    'yearly' => $yearlyProductionFundingArray,
                    'monthly' => $monthlyProductionFunding
                ],
                // Keep backward compatibility
                'yearly' => $yearlyProductionInsuranceArray,
                'monthly' => $monthlyProductionInsurance
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'people',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    /**
     * Roles whose Análise tab has no «Emissões na Real Vida Seguros» block
     * (LF-1375, decision 5 of 20/09: those numbers stay on the CEO only). The
     * figures are not shipped to them at all, so the tab cannot show them by
     * accident.
     *
     * Presentation, not authorization — see the note on PAYMENTS_HIDDEN_ROLES.
     */
    private const ANALYSE_WITHOUT_EMISSIONS_ROLES = [
        'AdministrativeCoordinator',
        // LF-1380 — a mesma regra (a decisão 5 de 20/09 deixa esses números só
        // ao CEO) para o Diretor de Operações.
        'OperationsDirector',
    ];

    public function analyse()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $currentYear = now()->year;

        // LF-1380 — Diretor de Operações em `propria_estrutura`: só as apólices
        // da estrutura dele. null = toda a empresa (todos os outros papéis).
        $scopeIds = $this->structureScopeIds(Auth::user());

        // Get cancelled policies by month for current year
        $cancelados = Policy::whereNotNull('cancel_date')
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('user_id', $scopeIds))
            ->whereYear('cancel_date', $currentYear)
            ->selectRaw('MONTH(cancel_date) as month, COUNT(*) as count')
            ->groupBy(DB::raw('MONTH(cancel_date)'))
            ->pluck('count', 'month')
            ->toArray();

        // «Recuperados» = policies that became active AGAIN: one row per
        // reactivation in policy_status_histories, written by
        // PolicyReactivationService for both the manual action and the RVS
        // status sync, dated by effective_date (the business date).
        // LF-100262: the RVS import's self-heal of a FALSE cancellation writes
        // 'active', not 'reactivated' — a policy that never left is not a
        // recovery, so it is not counted here (nor credited back by LF-150).
        //
        // Until LF-1375 this chart counted every non-cancelled policy by its
        // START month — new business under a heading that says "recovered".
        // Nothing in the app calls a new policy recovered; the only recovery
        // the system knows is a reactivation, so that is what the chart shows.
        $recuperados = $this->reactivationsByMonth($currentYear, $scopeIds);

        // Fill arrays with 0 for missing months
        $canceladosArray = [];
        $recuperadosArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $canceladosArray[] = $cancelados[$i] ?? 0;
            $recuperadosArray[] = $recuperados[$i] ?? 0;
        }

        $bignumbers = in_array($user_role, self::ANALYSE_WITHOUT_EMISSIONS_ROLES, true)
            ? []
            : $this->realVidaEmissions();

        // Get weekly data for current month
        $currentMonth = now()->month;
        $currentYear = now()->year;

        // Get weeks of current month
        $weeksData = [];
        $weekLabels = ["1ª Semana", "2ª Semana", "3ª Semana", "4ª Semana"];

        for ($week = 1; $week <= 4; $week++) {
            $startDay = ($week - 1) * 7 + 1;
            // The 4th "week" runs to the end of the month. It used to stop at
            // day 28 (min(28, daysInMonth)), so anything dated 29–31 was in
            // no week at all and the four rings never added up to the month.
            $endDay = $week === 4 ? now()->daysInMonth : $week * 7;

            $canceladosWeek = Policy::whereNotNull('cancel_date')
                ->when($scopeIds !== null, fn ($q) => $q->whereIn('user_id', $scopeIds))
                ->whereYear('cancel_date', $currentYear)
                ->whereMonth('cancel_date', $currentMonth)
                ->whereBetween(DB::raw('DAY(cancel_date)'), [$startDay, $endDay])
                ->count();

            $recuperadosWeek = PolicyStatusHistory::where('status', 'reactivated')
                ->when($scopeIds !== null, fn ($q) => $q->whereIn('policy_id', Policy::whereIn('user_id', $scopeIds)->select('id')))
                ->whereYear('effective_date', $currentYear)
                ->whereMonth('effective_date', $currentMonth)
                ->whereBetween(DB::raw('DAY(effective_date)'), [$startDay, $endDay])
                ->count();

            $weeksData['cancelados'][] = $canceladosWeek;
            $weeksData['recuperados'][] = $recuperadosWeek;
        }

        $resultados = [
            'dash' => [
                'cancelados' => $canceladosArray,
                'recuperados' => $recuperadosArray,
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'weeks' => [
                'week' => $weekLabels,
                'cancelados' => $weeksData['cancelados'],
                'recuperados' => $weeksData['recuperados']
            ],
            'bignumbers' => $bignumbers,
            // LF-1380 — de quem são estes números, para os ⓘ (null = empresa).
            'scope' => $this->structureScopeWording($scopeIds),
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'analyse',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    /**
     * Reactivations per month of a year: [month => count], months with none
     * absent. One history row per reactivation (a policy cancelled and
     * recovered twice counts twice — each is a recovery).
     */
    private function reactivationsByMonth(int $year, ?array $scopeIds = null): array
    {
        return PolicyStatusHistory::where('status', 'reactivated')
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('policy_id', Policy::whereIn('user_id', $scopeIds)->select('id')))
            ->whereYear('effective_date', $year)
            ->selectRaw('MONTH(effective_date) as month, COUNT(*) as count')
            ->groupBy(DB::raw('MONTH(effective_date)'))
            ->pluck('count', 'month')
            ->toArray();
    }

    /**
     * The «Emissões na Real Vida Seguros» trio: insurance proposals by current
     * status, company-wide, all time. Left exactly as it was (LF-1392 owns it).
     */
    private function realVidaEmissions(): array
    {
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $approvedStatus = ProposalStatus::where('slug', 'insurance-approved')->first();
        $pendingStatuses = ProposalStatus::insurancePendingIds();
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();

        $emissoesAceitas = Proposal::where('business_sector_id', $insuranceSector->id ?? 0)
            ->where('proposal_status_id', $approvedStatus->id ?? 0)
            ->count();

        $emissoesPendentes = Proposal::where('business_sector_id', $insuranceSector->id ?? 0)
            ->whereIn('proposal_status_id', $pendingStatuses)
            ->count();

        $emissoesNaoAceites = Proposal::where('business_sector_id', $insuranceSector->id ?? 0)
            ->where('proposal_status_id', $refusedStatus->id ?? 0)
            ->count();

        return [
            ['label' => 'Emissões Aceitas', 'value' => str_pad($emissoesAceitas, 3, '0', STR_PAD_LEFT)],
            ['label' => 'Emissões Pendentes de Resposta', 'value' => str_pad($emissoesPendentes, 3, '0', STR_PAD_LEFT)],
            ['label' => 'Emissões Não Aceites', 'value' => str_pad($emissoesNaoAceites, 3, '0', STR_PAD_LEFT)],
        ];
    }
    /**
     * Which users' leads the viewer may see on the dashboard Leads tab.
     *
     * Mirrors LeadController::scopeIds() EXACTLY so this tab and the Leads CRM
     * (board at /leads + report at /leads/relatorio) can never disagree about
     * who sees what: a consultant / trainee / real-estate agent sees only their
     * own leads (owned or assigned), a manager sees their whole structure plus
     * themselves, and the company-wide roles see everything. Null = no scoping.
     *
     * LF-1380 — one exception to "exactly": a Diretor de Operações whose
     * visibility scope (VisibilityScope, Definições Gerais) is
     * `propria_estrutura` gets their structure here, like a director, while
     * the Leads CRM still shows them every lead. The CRM is not governed by
     * that setting; the gap is recorded on the PR as an open decision.
     */
    private function leadsScopeIds(User $user): ?array
    {
        // LF-100503 — a regra é a do Centro de Leads (Lead::visibleScopeIds,
        // pela união dos papéis), não uma cópia que lia só o primeiro papel.
        $scopeIds = Lead::visibleScopeIds($user);

        // null for every company-wide role except a Diretor de Operações
        // restricted to their own structure (LF-1380).
        return $scopeIds === null ? $this->structureScopeIds($user) : $scopeIds;
    }

    /** Portuguese label for a lead interest (mirrors LeadController). */
    private function leadInterestLabel(string $interest): string
    {
        return match ($interest) {
            'seguro' => 'Seguro',
            'financiamento' => 'Financiamento',
            'imobiliario' => 'Imobiliário',
            default => ucfirst($interest),
        };
    }

    /**
     * The legacy proposal funnel — counts of Proposal rows by lifecycle status
     * per business sector. This used to BE the "Leads" tab, but it is a SALES /
     * recruiting funnel over the `proposals` table and has nothing to do with
     * the Leads CRM. It is preserved here under its own "Funil de Propostas"
     * section so the sales view is not lost. See LEAD_FUNNEL for the standing
     * caveats on these stage definitions.
     *
     * Scoped by proposal creator (as it always was) and by the same month/year
     * period as the leads funnel above it.
     */
    private function proposalFunnel(?array $scopeIds, Carbon $from, Carbon $to): array
    {
        $sector = request()->get('proposal_sector', 'insurances');
        if (! array_key_exists($sector, self::LEAD_FUNNEL)) {
            $sector = 'insurances';
        }
        $sectorId = BusinessSector::where('slug', $sector)->value('id');

        $proposals = fn () => Proposal::query()
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('creator_id', $scopeIds))
            ->where('business_sector_id', $sectorId)
            ->whereBetween('created_at', [$from, $to]);

        $funnel = array_map(function ($stage) use ($proposals) {
            $query = $proposals();

            if (is_string($stage['statuses'])) {
                $query->whereHas('status', fn ($q) => $q->where('slug', 'like', $stage['statuses']));
            } elseif (is_array($stage['statuses'])) {
                $query->whereHas('status', fn ($q) => $q->whereIn('slug', $stage['statuses']));
            }

            return ['title' => $stage['title'], 'value' => (string) $query->count()];
        }, self::LEAD_FUNNEL[$sector]);

        return ['sector' => $sector, 'funnel' => $funnel];
    }

    /**
     * Funnel stage definitions per sector, in display order.
     *
     * Each stage counts proposals sitting in the listed statuses, so the stages
     * are NOT mutually exclusive and do not add up to the first one.
     *
     * TODO (layout review): two pairs of stages are, by design of the original
     * mapping, the same query — "Aprovados para Apresentação" and
     * "Inscreveram-se na L&F" are both the approved/deeded status, and
     * "Participaram na Apresentação" is a subset of "Receberam 2º Contacto".
     * They will always show identical/nested numbers. Kept as-is on purpose
     * until the real stages are confirmed with the client.
     *
     * Open question for the client: these labels describe recruiting consultants
     * ("Inscreveram-se na L&F"), not selling to customers. If the tab is meant
     * for commercial leads the stages have to be redefined before these queries
     * are worth refining.
     */
    private const LEAD_FUNNEL = [
        'insurances' => [
            ['title' => 'Preenchimento de Formulário', 'statuses' => null],
            ['title' => 'Aprovados para Apresentação',  'statuses' => ['insurance-approved']],
            ['title' => 'Atenderam a 1º Contacto',      'statuses' => 'insurance-pending%'],
            ['title' => 'Receberam 2º Contacto',        'statuses' => ['insurance-pending-acceptance', 'insurance-pending-validation']],
            ['title' => 'Participaram na Apresentação', 'statuses' => ['insurance-pending-acceptance']],
            ['title' => 'Inscreveram-se na L&F',        'statuses' => ['insurance-approved']],
        ],
        'fundings' => [
            ['title' => 'Preenchimento de Formulário', 'statuses' => null],
            ['title' => 'Aprovados para Apresentação',  'statuses' => ['funding-deeded']],
            ['title' => 'Atenderam a 1º Contacto',      'statuses' => 'funding-pending%'],
            ['title' => 'Receberam 2º Contacto',        'statuses' => ['funding-pending-acceptance', 'funding-pending-validation']],
            ['title' => 'Participaram na Apresentação', 'statuses' => ['funding-pending-deed']],
            ['title' => 'Inscreveram-se na L&F',        'statuses' => ['funding-deeded']],
        ],
    ];

    public function leads()
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // Leads are scoped to what the viewer is responsible for — see
        // leadsScopeIds() (same visibility as the Leads CRM board/report). Every
        // count below goes through $leads() so the scope, interest filter and
        // period can never be forgotten on one of them.
        $scopeIds = $this->leadsScopeIds($user);

        // Interest filter maps to the lead's `interest`
        // (seguro / financiamento / imobiliário). Empty = all interests.
        $interest = request()->get('interest');
        if (! in_array($interest, Lead::INTERESTS, true)) {
            $interest = null;
        }

        // Period filter, applied to the lead's created_at. Empty month = whole year.
        $currentYear = now()->year;
        $year = (int) request()->get('year', $currentYear);
        if ($year > $currentYear || $year < $currentYear - 4) {
            $year = $currentYear;
        }

        $monthInput = request()->get('month', now()->month);
        $month = (is_numeric($monthInput) && $monthInput >= 1 && $monthInput <= 12)
            ? (int) $monthInput
            : null;

        $from = $month
            ? Carbon::create($year, $month, 1)->startOfDay()
            : Carbon::create($year, 1, 1)->startOfDay();
        $to = $month
            ? $from->copy()->endOfMonth()->endOfDay()
            : Carbon::create($year, 12, 31)->endOfDay();

        // Factory so every count shares the same scope + interest + period. The
        // scope is owner OR assigned consultant — exactly LeadController::applyScope().
        $leads = fn () => Lead::query()
            ->when($scopeIds !== null, fn ($q) => $q->where(function ($w) use ($scopeIds) {
                $w->whereIn('owner_id', $scopeIds)
                    ->orWhereIn('assigned_consultant_id', $scopeIds);
            }))
            ->when($interest !== null, fn ($q) => $q->where('interest', $interest))
            ->whereBetween('created_at', [$from, $to]);

        // Pipeline funnel — always all six stages in order, counted by status.
        $rawStage = $leads()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $funnel = array_map(fn ($status) => [
            'status' => $status,
            'title' => Lead::statusLabel($status),
            'value' => (string) ($rawStage[$status] ?? 0),
        ], Lead::STATUSES);

        // KPIs — the XD "KPIs Principais" row (Consultor - Dashboard Nova – 2,
        // LEADS tab): four cards, mirrored by /leads/relatorio
        // (LeadController::report) and additionally narrowed to the interest +
        // period filters of this tab. The buckets are DISJOINT and complete:
        //
        //   Novas       = status `novo` with no first contact yet
        //                 (first_attempt_at IS NULL AND attempt_count = 0)
        //   Tratamento  = in-flight: status contactado / qualificado / proposta,
        //                 PLUS status `novo` that already has a first attempt
        //                 (first_attempt_at set OR attempt_count > 0) — the
        //                 complement of Novas inside `novo`, so the two buckets
        //                 never double-count
        //   Convertidas = status `ganho`
        //   Perdidas    = status `perdido` (funnel card + explainer, not a KPI card)
        //
        // Invariant: Novas + Tratamento + Convertidas + Perdidas = Total.
        $total = (int) $leads()->count();
        $novas = (int) $leads()->where('status', 'novo')
            ->whereNull('first_attempt_at')
            ->where('attempt_count', 0)
            ->count();
        $tratamento = (int) $leads()->where(function ($q) {
            $q->whereIn('status', ['contactado', 'qualificado', 'proposta'])
                ->orWhere(fn ($w) => $w->where('status', 'novo')
                    ->where(fn ($x) => $x->whereNotNull('first_attempt_at')->orWhere('attempt_count', '>', 0)));
        })->count();
        $ganho = (int) $leads()->where('status', 'ganho')->count();
        $perdido = (int) $leads()->where('status', 'perdido')->count();
        $kpis = [
            'total' => $total,
            'novas' => $novas,
            'tratamento' => $tratamento,
            'convertidas' => $ganho,
            'perdido' => $perdido,
            'conversion_rate' => $total > 0 ? round($ganho / $total * 100, 1) : 0.0,
        ];

        // Legacy proposal funnel, kept under its own "Funil de Propostas"
        // section (see proposalFunnel()). Scoped by proposal creator + the same
        // period, with its own Seguros/Crédito sector toggle.
        $proposalFunnel = $this->proposalFunnel($scopeIds, $from, $to);

        $scopeLabel = match (true) {
            $scopeIds === null       => 'Todas as leads da L&F',
            // LF-100640 — the trainee's scope is empty (training mode, no real lead).
            $scopeIds === []         => 'Sem leads reais (modo de treino)',
            count($scopeIds) === 1   => 'Apenas as tuas leads',
            default                  => 'Tu e a tua equipa (' . count($scopeIds) . ' pessoas)',
        };

        $resultados = [
            'funnel' => $funnel,
            'kpis' => $kpis,
            'interests' => array_map(fn ($i) => [
                'value' => $i,
                'label' => $this->leadInterestLabel($i),
            ], Lead::INTERESTS),
            'proposal_funnel' => $proposalFunnel['funnel'],
            'filters' => [
                'interest' => $interest,
                'month'  => $month,
                'year'   => $year,
                'proposal_sector' => $proposalFunnel['sector'],
            ],
            'years' => array_values(range($currentYear, $currentYear - 4)),
            'scope_label' => $scopeLabel,
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'leads',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    /**
     * Roles whose Contratos tab counts PEOPLE, not policies (LF-1375,
     * decision 4 of 20/09): the Coordenadora Administrativa reads "contratos"
     * as the company's staff contracts — who is on the books, by job title.
     */
    private const STAFF_CONTRACTS_ROLES = ['AdministrativeCoordinator'];

    /**
     * Accounts that are not staff: the technical super-user (Outsmartis) is
     * never one of the company's people, and «Inativo(a)» is how a
     * collaborator is archived (StaffController::archive → syncRoles(['Inactive'])),
     * so it is the "no longer on the books" state rather than a job title.
     */
    private const NON_STAFF_ROLES = ['SuperAdmin'];
    private const ARCHIVED_ROLE = 'Inactive';

    public function contracts()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // LF-1376 (proposta, atrás de Features::experimental): com a flag
        // ligada estes quatro separadores deixam de fazer parte do painel da
        // Financeira. Um URL antigo (ou um favorito) passa a aterrar no
        // separador que os substituiu, em vez de num painel que a barra de
        // separadores já não oferece. O CEO mantém-nos.
        if ($this->financialTabRetired($user_role, 'contracts')) {
            return redirect()->route('dashboard.close');
        }

        if (in_array($user_role, self::STAFF_CONTRACTS_ROLES, true)) {
            return Inertia::render('Dashboard/Index', [
                'role' => $user_role,
                'reference' => 'contracts',
                'resultados' => $this->staffContracts(),
            ]);
        }

        $currentYear = now()->year;
        $currentMonth = now()->month;
        $previousMonth = $currentMonth > 1 ? $currentMonth - 1 : 12;
        $previousYear = $currentMonth > 1 ? $currentYear : $currentYear - 1;

        // Get policy statuses
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();

        // Get proposal statuses for contracts
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $approvedStatus = ProposalStatus::where('slug', 'insurance-approved')->first();
        $pendingStatuses = ProposalStatus::insurancePendingIds();
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();

        // «Emissões na Real Vida». LF-100291: o selector de mês do bloco passa a
        // filtrar no servidor (emissoes_month / emissoes_year). Sem mês, os
        // totais de sempre. Com mês, cada número pela data que o define:
        // apólice ativa pela data de início, cancelada pela data de
        // cancelamento, proposta (pendente ou recusada) pela data de criação.
        $emissoesMonth = (int) request()->query('emissoes_month', 0);
        $emissoesYear = (int) request()->query('emissoes_year', $currentYear);
        $inMonth = function ($query, string $column) use ($emissoesMonth, $emissoesYear) {
            if ($emissoesMonth >= 1 && $emissoesMonth <= 12) {
                $query->whereYear($column, $emissoesYear)->whereMonth($column, $emissoesMonth);
            }
            return $query;
        };

        // Calculate contract statistics
        $contratosFinalizados = $inMonth(Policy::where('policy_status_id', $activeStatus->id), 'start_date')->count();
        $contratosPendentes = $inMonth(Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereIn('proposal_status_id', $pendingStatuses), 'proposals.created_at')
            ->count();
        $contratosRejeitadosCancelados = $inMonth(Policy::where('policy_status_id', $cancelledStatus->id), 'cancel_date')->count() +
            $inMonth(Proposal::where('business_sector_id', $insuranceSector->id)
                ->where('proposal_status_id', $refusedStatus->id), 'proposals.created_at')
                ->count();

        // Get contracts signed this month
        $contratosAssinados = Policy::where('policy_status_id', $activeStatus->id)
            ->whereYear('start_date', $currentYear)
            ->whereMonth('start_date', $currentMonth)
            ->count();

        // Get contracts signed previous month
        $contratosAssinadosAnterior = Policy::where('policy_status_id', $activeStatus->id)
            ->whereYear('start_date', $previousYear)
            ->whereMonth('start_date', $previousMonth)
            ->count();

        // Calculate variation
        $variacaoContratos = $contratosAssinadosAnterior > 0
            ? round((($contratosAssinados - $contratosAssinadosAnterior) / $contratosAssinadosAnterior) * 100, 1)
            : ($contratosAssinados > 0 ? 100 : 0);

        // Get chart data - gastosInternos by month (commission expenses)
        //
        // LF-1376 — a coluna do mês é `commissions.month` (o mês A QUE a
        // comissão diz respeito), não MONTH(commissions.created_at) (o mês em
        // que a geração correu). Os dois nunca coincidem: na base de dev cada
        // uma das 71 comissões foi criada no mês SEGUINTE ao seu (2026-3
        // criada em abril, 2026-7 criada em agosto), por isso o gráfico
        // aparecia inteiro deslocado um mês para a frente e não batia certo
        // com os cartões ao lado, que já liam year/month. Vale para os cinco
        // gráficos que somam comissões por mês (Contratos, Despesas ×2, Total
        // e Carteiras).
        $gastosInternos = CommissionPolicy::whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            ->selectRaw('commissions.month as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('commissions.month')
            ->pluck('total', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $gastosInternosArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $gastosInternosArray[] = round($gastosInternos[$i] ?? 0, 2);
        }

        // Get ranking - top users by number of contracts signed this month
        $ranking = Policy::where('policy_status_id', $activeStatus->id)
            ->whereYear('start_date', $currentYear)
            ->whereMonth('start_date', $currentMonth)
            ->with('user')
            ->get()
            ->groupBy('user_id')
            ->map(function($policies, $userId) {
                $user = $policies->first()->user;
                return [
                    'name' => $user->name ?? 'N/A',
                    'value' => $policies->count(),
                    'avatar' => $user->photo ?? null
                ];
            })
            ->sortByDesc('value')
            ->take(10)
            ->values()
            ->toArray();

        // LF-100291 — os dois blocos de arquivo vêm da biblioteca de contratos
        // (consultant_contracts, PR #409); só «Emissões na Real Vida» conta
        // apólices. Antes os três blocos serviam os mesmos três números.
        $library = ConsultantContract::library();

        $resultados = [
            'porcargo' => $this->contractsByRole($library),
            'mediadores' => $this->contractsByStatus($library->where('role', 'Consultant')),
            'emissoes' => [
                ['label' => 'Contratos Finalizados', 'value' => (string) $contratosFinalizados],
                ['label' => 'Contratos Pendentes', 'value' => str_pad($contratosPendentes, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => str_pad($contratosRejeitadosCancelados, 2, '0', STR_PAD_LEFT)]
            ],
            'dash' => [
                'gastosInternos' => $gastosInternosArray,
                'recuperados' => $gastosInternosArray, // Fallback
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'contracts' => [
                'assinados' => $contratosAssinados,
                'variacao' => $variacaoContratos,
                'ranking' => $ranking
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'contracts',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    /**
     * LF-100291 — «Contratos - Por cargo»: por cargo da biblioteca, quantas
     * pessoas têm o contrato finalizado em arquivo, sobre quantas há. Um
     * cartão por cargo, mesmo a zero, para a ausência se ver.
     */
    private function contractsByRole(Collection $library): array
    {
        return collect(ConsultantContract::HOLDER_ROLES)->map(function ($label, $role) use ($library) {
            $people = $library->where('role', $role);
            $done = $people->where('status', ConsultantContract::STATUS_FINALIZADO)->count();

            return [
                'role' => $role,
                'label' => $label,
                'finalizados' => $done,
                'total' => $people->count(),
                'value' => $done . ' de ' . $people->count(),
            ];
        })->values()->all();
    }

    /**
     * LF-100291 — «Contratos - Mediadores»: os contratos dos consultores por
     * estado. Quem não tem linha na biblioteca conta como pendente, como na
     * página que o cartão abre (ConsultantContract::library).
     */
    private function contractsByStatus(Collection $rows): array
    {
        $labels = [
            ConsultantContract::STATUS_FINALIZADO => 'Contratos Finalizados',
            ConsultantContract::STATUS_PENDENTE => 'Contratos Pendentes',
            ConsultantContract::STATUS_REJEITADO => 'Contratos Rejeitados',
        ];

        return collect($labels)->map(fn ($label, $status) => [
            'status' => $status,
            'label' => $label,
            'value' => (string) $rows->where('status', $status)->count(),
        ])->values()->all();
    }

    /**
     * The Contratos tab as headcount: active people per job title.
     *
     * "Active" = every account that is not archived («Inativo(a)») and not the
     * technical super-user. No date filter — it is the state of the books
     * right now (a role change is not dated anywhere the dashboard could read
     * it from, other than RoleHistory, which is not what "quantas pessoas
     * temos" asks). Job titles with nobody are not listed; the total counts
     * people, not role assignments, so an account holding two roles (none on
     * dev today) shows under both titles but once in the total.
     */
    private function staffContracts(): array
    {
        $labels = Role::query()->pluck('display_name', 'name');
        $excluded = array_merge(self::NON_STAFF_ROLES, [self::ARCHIVED_ROLE]);

        // ONE rule for the three numbers: a person is staff when they hold at
        // least one role and none of the excluded ones. Applied to the PERSON,
        // never to the role row — the three used to disagree (the cards
        // filtered role rows, the total filtered users, "Arquivados" counted a
        // role), so someone holding «Consultor» AND «Inativo(a)» appeared in
        // the Consultor card and in Arquivados while missing from the total,
        // and the cards stopped adding up. Nobody holds two roles today, but
        // LF-313 is precisely about giving people two.
        $isStaff = fn ($query) => $query
            ->whereHas('roles')
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', $excluded));

        $perRole = DB::table('users')
            ->join('model_has_roles', function ($join) {
                $join->on('model_has_roles.model_id', '=', 'users.id')
                    ->where('model_has_roles.model_type', User::class);
            })
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            // The person is staff (no excluded role anywhere on the account)…
            ->whereNotExists(function ($q) use ($excluded) {
                $q->select(DB::raw(1))
                    ->from('model_has_roles as excluded_link')
                    ->join('roles as excluded_roles', 'excluded_roles.id', '=', 'excluded_link.role_id')
                    ->whereColumn('excluded_link.model_id', 'users.id')
                    ->where('excluded_link.model_type', User::class)
                    ->whereIn('excluded_roles.name', $excluded);
            })
            ->selectRaw('roles.name as role, COUNT(DISTINCT users.id) as total')
            ->groupBy('roles.name')
            ->pluck('total', 'role');

        $rank = StaffController::ROLE_RANKS;

        $byRole = $perRole->map(fn ($total, $role) => [
            'role' => $role,
            'label' => $labels[$role] ?? $role,
            'value' => (int) $total,
        ])
            ->sortBy(fn ($row) => [$rank[$row['role']] ?? 50, $row['label']])
            ->values()
            ->all();

        return [
            'staff' => [
                'by_role' => $byRole,
                'active' => $isStaff(User::query())->count(),
                // The complement of the same rule for the archived half:
                // anyone carrying «Inativo(a)». Not a partition of every
                // account — a SuperAdmin-only account is in neither number,
                // which is what NON_STAFF_ROLES is for.
                'archived' => User::role(self::ARCHIVED_ROLE)->count(),
            ],
        ];
    }

    /**
     * Job titles as they read in the interface. Roles are stored as English
     * identifiers; the team carousel shows the Portuguese title under each name.
     */
    private const ROLE_LABELS = [
        'Consultant' => 'Consultor',
        'TeamDirector' => 'Diretor de Equipa',
        'JuniorDistrictDirector' => 'Diretor Distrital Júnior',
        'Coordinator' => 'Coordenador',
        'NationalCoordinator' => 'Coordenador Nacional',
        'OperationsDirector' => 'Diretor de Operações',
        'Trainee' => 'Estagiário',
    ];

    /**
     * The people a team dashboard reports on: the viewer's direct reports.
     *
     * LF-100342 (reunião de 25/09): a produção de equipa soma TODA a
     * estrutura abaixo do observador — seja qual for o papel, e com os
     * diretos pelo pai efetivo de ProductionStructure (Supervision ativa,
     * senão supervisor_id), a mesma definição que a Análise de Performance e o
     * Ranking usam. O PRÓPRIO continua fora: os valores dele vivem no
     * separador Pessoal (decisão do #367, validada pelo Francisco a 23/09).
     * Para o incluir, reverter o commit que o tirou (ver o PR #422).
     *
     * The RAIL is direct reports; the NUMBERS are not. On the Equipa tab each
     * card on the rail stands for that person plus everyone under them (always,
     * since the #367 retired the Individual / Com equipa switch — see
     * buildTeamPayload()), so the counters cover the whole subtree without the
     * rail growing a second row of faces for people the viewer does not manage
     * directly.
     */
    private function teamMembers(User $user)
    {
        // LF-100342 — os diretos pelo pai efetivo, por isso quem só está
        // ligado pela tabela de supervisões deixa de ficar de fora. O próprio
        // NÃO entra (vive no separador Pessoal).
        return User::whereIn('id', $this->structure()->directReportIds($user->id))
            ->with('roles')
            ->orderBy('name')
            // LF-100287 — desempate por id: duas pessoas com o mesmo nome não
            // têm ordem definida, e members/roots/scope_ids seguem esta.
            ->orderBy('id')
            ->get();
    }

    /** A estrutura de produção de hoje, lida uma vez por pedido. */
    private function structure(): ProductionStructure
    {
        return ProductionStructure::forRequest();
    }

    /**
     * Roles for which the "Mais >>" warning can ever be due.
     *
     * ProposalsController narrows by `getTeamMembers()` for three roles
     * (ProposalsController.php:321) — TeamDirector, JuniorDistrictDirector and
     * CreditTeamManager — but only the first can ever come out SHORT, and this
     * list is the first one only. The other two are not omissions:
     *
     *  - JuniorDistrictDirector: getTeamMembers() is already getAllSubordinates(),
     *    so the destination's set contains this tab's — which is built by
     *    subtreeByRoot() from the direct reports and capped at 10 levels, so it
     *    is the SHORTER of the two even in a hierarchy deeper than the cap.
     *    The comparison can only answer false.
     *  - CreditTeamManager: never reaches this payload at all. No team tab in
     *    teamTabRoles() (DashboardAccess::ROUTE_ROLES) lists that role.
     *
     * This list is NOT what makes the warning correct — the comparison in
     * buildTeamPayload() is, and it answers false for these two by itself
     * (the test pins that for the DDJ). What the narrowing buys is the crash
     * path: getTeamMembers() for a DDJ is the UNGUARDED recursion in
     * User::getAllSubordinates(), one query per node and no "already seen"
     * filter, so a single row with supervisor_id = id exhausted 512 MB on
     * /painel/equipa — a tab that answered in 0,14 s before this block existed
     * and whose own defence against cycles (subtreeByRoot) was the property
     * documented in docs/dashboards/de-ddj.md. Calling it only for a
     * TeamDirector keeps that property: there getTeamMembers() is
     * getDirectSubordinates(), a single query.
     *
     * LF-100264 — the destination now narrows by getTeamViewScope(), which for
     * a TeamDirector is the whole subtree, so this block walks
     * getAllSubordinates() for him too. That walk carries its own cycle guard
     * (User::getAllSubordinates keeps a $visited set, LF-1506), so a
     * self-supervising viewer terminates; the cost is one query per node of the DE's tree.
     * The warning stays: it is still due when the counted set outruns the
     * list — the «rede inteira» visibility setting, or a person linked only
     * through the supervisions table, which ProductionStructure follows and
     * getAllSubordinates() (users.supervisor_id) does not.
     */
    private const DRILLDOWN_TEAM_SCOPED_ROLES = ['TeamDirector'];

    /**
     * Each of these people plus everyone under them, kept apart by branch:
     * [rootId => [rootId, …descendants]].
     *
     * Feeds the "Com a equipa" scope on the Equipa tab, where a Diretor de
     * Distrito Júnior wants his three directors to stand for their teams rather
     * than for their own sales.
     *
     * Delegated to ProductionStructure (LF-100342): two queries for the whole
     * org chart instead of one per node, one effective parent per person (so
     * nobody is counted in two branches — LF-100118), and an "already seen"
     * filter because supervisor_id can hold cycles and a cycle must not hang
     * the request.
     */
    private function subtreeByRoot(array $rootIds): array
    {
        $branches = $this->structure()->branches($rootIds);

        // LF-100342 — SE o observador estiver no seu próprio carrossel (não
        // está: teamMembers() deixa-o no Pessoal), o cartão dele conta SÓ por
        // si: a estrutura dele já está nos cartões dos diretos. Fica para que
        // incluir o próprio seja só reverter teamMembers().
        $viewerId = Auth::id();
        if ($viewerId !== null && isset($branches[$viewerId])) {
            $branches[$viewerId] = [$viewerId];
        }

        return $branches;
    }

    /**
     * Everyone below the viewer in the org chart, at any depth, optionally
     * narrowed to one role.
     *
     * The DE's / DDJ's / C's tabs belong to the roles above a team — CEO,
     * Coordinator, NationalCoordinator. For the Coordinator a subtree is the
     * answer: they only ever see their own branch. The Coordenador Nacional
     * does NOT go through here any more — see networkMembers().
     */
    private function subtreeMembers(User $user, string $role)
    {
        // LF-100342 + LF-1380 (revisão) — a mesma estrutura que o separador
        // Equipa (pai efetivo, à prova de ciclos). Via subtreeByRoot(), que o
        // resto do dashboard já usa e que serve também o Diretor de Operações
        // em `propria_estrutura`; o próprio sai, como antes.
        // Direto à ProductionStructure e não pelo subtreeByRoot(): esse reduz o
        // ramo do PRÓPRIO observador a [ele] (LF-100342, #422), o que aqui
        // esvaziava o separador inteiro (junção do #422 com o #446).
        $ids = $this->structure()->descendantIds($user->id);

        return User::whereIn('id', $ids)
            ->whereHas('roles', fn ($q) => $q->where('name', $role))
            ->with('roles')
            ->orderBy('name')
            // LF-100287 — desempate por id: duas pessoas com o mesmo nome não
            // têm ordem definida, e members/roots/scope_ids seguem esta.
            ->orderBy('id')
            ->get();
    }

    /**
     * Roles whose C's / DE's / DDJ's tabs report on the WHOLE production
     * network, not on the branch under the viewer.
     *
     * LF-1374 — the Coordenador Nacional coordinates the whole of L&F's
     * production, and there are two of them: both must read the same network
     * figures, whatever the org chart says about who reports to whom. A
     * subtree could never give that: it depends on supervisor_id, which most
     * of the network does not carry (on the production data 349 of the 377
     * consultants have no supervisor, and the CEO's own subtree is 14 people),
     * and two coordinators with different branches would see different
     * "national" numbers.
     *
     * LF-100341 (reunião de 25/09): TODOS os coordenadores — Coordenador,
     * Coordenador Nacional, Norte e Sul — veem a carteira global de produção da
     * rede. A lista é a de ProductionScope, a regra única dos coordenadores; o
     * Coordenador deixou de ver só o próprio ramo. A produção pessoal do CEO
     * não entra nestes separadores porque cada um lista os detentores de UM
     * papel da rede comercial (Consultor, DE, DDJ).
     *
     * The CEO is deliberately NOT here yet: their dashboard is validated under
     * its own card (LF-1378), which decides whether to add 'CEO' to this list.
     */
    private const NETWORK_WIDE_ROLES = ProductionScope::COORDINATOR_ROLES;

    /**
     * Everyone in the company holding one role, whoever they report to.
     */
    private function networkMembers(string $role)
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', $role))
            ->with('roles')
            ->orderBy('name')
            // LF-100287 — desempate por id: duas pessoas com o mesmo nome não
            // têm ordem definida, e members/roots/scope_ids seguem esta.
            ->orderBy('id')
            ->get();
    }

    /**
     * The people one of the C's / DE's / DDJ's tabs reports on for this viewer:
     * the whole network for NETWORK_WIDE_ROLES, the viewer's branch otherwise.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: bool} members, and
     *         whether they are the whole network (the tab words itself with it).
     */
    private function tabMembers(User $user, string $role): array
    {
        if (self::readsWholeNetwork($user)) {
            return [$this->networkMembers($role), true];
        }

        return [$this->subtreeMembers($user, $role), false];
    }

    /**
     * The roles a `scope=network&network_role=…` marker may name: the three the
     * C's / DE's / DDJ's tabs are about.
     *
     * Lives here, beside readsWholeNetwork(), because this is the class both
     * destination controllers already call "the one place that decides" — and
     * because the list was in three places and drifting: a named constant in
     * ProcessManagementController, an inline array in ProposalsController, and
     * a third copy in the JS net. A fourth role would have needed three edits
     * and only one of them would have noticed (LF-1374).
     *
     * Public for the same reason readsWholeNetwork() is: the lists those tabs
     * link to have to answer the same question, and answering it from a literal
     * of their own is how the copies started.
     */
    public const NETWORK_MARKER_ROLES = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    /**
     * Whether this viewer's C's / DE's / DDJ's tabs are the whole company.
     *
     * Public because the lists those tabs link to have to answer the same
     * question: ProposalsController and ProcessManagementController both
     * resolve `scope=network` through it instead of trusting a role name in
     * the query string.
     */
    public static function readsWholeNetwork(?User $user): bool
    {
        // LF-100503 — pela união dos papéis, não pelo primeiro (a mesma regra
        // encaixada de Lead::visibleScopeIds): um papel da rede chega; senão
        // decide a definição de cada papel governado que o utilizador tenha.
        $roles = self::roleNames($user);

        if ($roles->intersect(self::NETWORK_WIDE_ROLES)->isNotEmpty()) {
            return true;
        }

        // LF-1380 — para o Diretor de Operações quem decide é a definição de
        // backoffice (VisibilityScope), pela definição DO PAPEL do dashboard,
        // como team() faz para o DE/DDJ. Por omissão `rede_inteira`.
        return $roles->intersect(self::SCOPE_GOVERNED_NETWORK_ROLES)
            ->contains(fn ($role) => VisibilityScope::settingFor($role) === VisibilityScope::WHOLE_NETWORK);
    }

    /** Os papéis do utilizador, sem espaços (como os nomes das páginas). */
    private static function roleNames(?User $user): \Illuminate\Support\Collection
    {
        return ($user?->getRoleNames() ?? collect())
            ->map(fn ($role) => str_replace(' ', '', (string) $role))
            ->values();
    }

    /**
     * LF-1380 — papéis cujo dashboard lê a rede inteira OU só a própria
     * estrutura conforme a definição «âmbito de visibilidade por cargo»
     * (VisibilityScope, Definições Gerais), em vez de o código o fixar como
     * NETWORK_WIDE_ROLES faz para o Coordenador Nacional.
     *
     * A definição governa, para estes papéis, os separadores C's / DE's /
     * DDJ's (tabMembers(), via readsWholeNetwork()) E os números de empresa do
     * mesmo dashboard — Leads, Crédito, Produção e Análise — que leem
     * structureScopeIds(). As Cobranças NÃO: ficam no âmbito das Apólices em
     * Risco (scopeFor, a estrutura) com qualquer valor — ver charges(). Com `rede_inteira` tudo é a rede; com
     * `propria_estrutura` tudo é a subárvore do utilizador (supervisor_id).
     */
    private const SCOPE_GOVERNED_NETWORK_ROLES = ['OperationsDirector'];

    /**
     * The company-number scope of this dashboard request: companyScopeIdsFor().
     *
     * @return int[]|null
     */
    private function structureScopeIds(User $user): ?array
    {
        return self::companyScopeIdsFor($user);
    }

    /**
     * LF-1380 — os ids a que os números «de empresa» deste utilizador ficam
     * limitados, ou null quando não há limite a aplicar AQUI.
     *
     * null para todos os papéis fora de SCOPE_GOVERNED_NETWORK_ROLES — cada
     * separador continua a aplicar a regra que já tinha para eles — e para um
     * Diretor de Operações em `rede_inteira`. Um Diretor de Operações em
     * `propria_estrutura` recebe ele próprio mais toda a gente abaixo dele
     * (supervisor_id), percorrida com subtreeByRoot(), que resiste a ciclos —
     * o mesmo conjunto que getAllSubordinates() dá numa hierarquia sem ciclos
     * e com menos de 10 níveis, que é a conta de subtreeMembers() nos
     * separadores de estrutura e de scopeFor() nas Cobranças.
     *
     * LF-1861 — public and static so Mida's company production reads exactly
     * the ids this screen reads (structureScopeIds() calls it).
     *
     * @return int[]|null
     */
    public static function companyScopeIdsFor(User $user): ?array
    {
        // LF-100503 — qualquer papel governado conta, não só o primeiro: um
        // [Consultor + Diretor de Operações em `propria_estrutura`] ficava sem
        // limite e o separador Leads mostrava-lhe a empresa toda.
        if (self::roleNames($user)->intersect(self::SCOPE_GOVERNED_NETWORK_ROLES)->isEmpty()
            || self::readsWholeNetwork($user)) {
            return null;
        }

        // subtreeByRoot() e não getAllSubordinates(): supervisor_id pode ter
        // ciclos, e a recursão sem «já vistos» pendurava cinco separadores
        // (revisão do LF-1380). A raiz vem incluída. memberIds() e não
        // subtreeByRoot([$user->id]): este reduz o ramo do próprio observador a
        // [ele] (LF-100342, #422) — ver subtreeMembers().
        return array_values(array_map('intval', ProductionStructure::forRequest()->memberIds($user->id)));
    }

    /**
     * LF-1380 — de quem são os números de um separador de empresa, para os ⓘ
     * (ProductionDashboard / Analyze / CreditPanel leem `scope.who`). null =
     * o texto de sempre («de toda a empresa»).
     *
     * @param  int[]|null  $scopeIds
     */
    private function structureScopeWording(?array $scopeIds): ?array
    {
        if ($scopeIds === null) {
            return null;
        }

        return [
            'who' => 'da tua estrutura (tu e quem está abaixo de ti: ' . count($scopeIds) . ' pessoas)',
            'subject' => 'A tua estrutura',
        ];
    }

    /**
     * The Equipa tab, shared by every dashboard that reports on other people:
     * a DE's consultants, a DDJ's directors, and the CEO's DE's / DDJ's / C's
     * tabs. They all render the same component, so they all build the same
     * payload — only the membership differs.
     */
    private function buildTeamPayload($members, bool $network = false, ?string $networkRole = null): array
    {
        $memberIds = $members->pluck('id')->all();
        $viewerRole = str_replace(' ', '', Auth::user()?->getRoleNames()->first() ?? '');

        // The carousel doubles as the filter for the whole tab: "Todos" reports
        // on the team, picking someone narrows every block below to that person.
        // An id that is not on this viewer's team falls back to "Todos", so the
        // parameter cannot be used to read someone else's numbers.
        $selectedMember = (int) request()->get('team_member');
        $selectedMember = in_array($selectedMember, $memberIds, true) ? $selectedMember : null;

        // "Com a equipa" makes each person in the carousel stand for their own
        // structure. Counting the direct subordinates alone answers the question
        // a Diretor de Equipa asks (those consultants are what he manages), but
        // not the one a Diretor de Distrito Júnior asks: his three directors sold
        // 6 policies this month while the district sold 22, and the district was
        // nowhere on screen.
        //
        // O separador Equipa mostra SEMPRE a estrutura: cada pessoa do carrossel
        // conta a produção dela MAIS a de quem está abaixo dela. O interruptor
        // "Individual / Com equipa" foi retirado — o âmbito individual do
        // próprio utilizador vive no separador Pessoal. Continua a poder-se
        // focar numa só pessoa clicando-a no carrossel.
        //
        // SÓ o separador Equipa (`team()`, que chama com $networkRole === null).
        // Os separadores de estrutura C's/DE's/DDJ's passam um $networkRole e
        // mantêm-se em âmbito individual: aí o carrossel já traz todos os
        // detentores do papel e somar a subárvore de cada um só puxaria pessoas
        // de OUTROS papéis, quebrando a disjunção entre os separadores (LF-1374).
        $teamScope = $networkRole === null;

        $roots = $selectedMember ? [$selectedMember] : $memberIds;

        // [rootId => ids counted for that root]. In personal scope a root is just
        // itself, which is exactly the previous behaviour.
        $branches = $teamScope
            ? $this->subtreeByRoot($roots)
            : array_combine($roots, array_map(fn ($id) => [$id], $roots));

        // Every query below is scoped to these ids. An empty team produces an
        // empty IN (), which is what we want: zeros, not the company total.
        $scopeIds = $branches
            ? array_values(array_unique(array_merge(...array_values($branches))))
            : [];

        // Whether the choice is worth offering: only when someone in the carousel
        // has people under them, otherwise both modes return the same number and
        // the control looks broken. Asked of the data, not of the job title — the
        // org chart has consultants supervising twenty people and directors
        // supervising none.
        //
        // LF-100342 — pela estrutura efetiva, e sem contar o próprio
        // observador: o cartão dele conta só por si, logo não «inclui a
        // estrutura» nenhuma.
        $scopeAvailable = !$network
            && collect($memberIds)->contains(
                fn ($id) => $id !== Auth::id() && $this->structure()->directReportIds($id) !== []
            );

        // Whether "Mais >>" can open a SHORTER list than the counter beside it.
        //
        // The counters here are built from $scopeIds. The lists they open are
        // not: ProposalsController intersects whatever ids the link carries
        // with `getTeamViewScope() + self`. Until LF-100264 that was
        // getTeamMembers(), DIRECT reports only for a TeamDirector, so a DE
        // whose consultants have consultants of their own read "Ativas 56"
        // over a list of 27. André's decision (20/10/2026): for VIEWING a DE's
        // team is the whole structure below him, so card and list agree; for
        // EDITING (roles, the staff record, a process) it stays the directs.
        //
        // The warning is still computed rather than dropped, because the two
        // sets can still differ: the counters follow ProductionStructure (the
        // supervisions table, else users.supervisor_id), the destination
        // follows users.supervisor_id. It never over-shows — the list is
        // always a subset of what was counted — and it appears only when it is
        // actually true.
        //
        // The role gate is about COST, not correctness — see
        // DRILLDOWN_TEAM_SCOPED_ROLES.
        $drilldownLimited = false;

        if (!empty($scopeIds) && in_array($viewerRole, self::DRILLDOWN_TEAM_SCOPED_ROLES, true)) {
            // LF-100264: what the destination honours is the VIEW scope.
            $drilldownIds = Auth::user()->getTeamViewScope()->pluck('id')->push(Auth::id())->unique()->all();
            $drilldownLimited = !empty(array_diff($scopeIds, $drilldownIds));
        }

        // LF-100309 — um separador de rede para quem as listas de destino NÃO
        // são de rede (o DE / DDJ a quem a definição deu a rede inteira): o
        // cartão conta a empresa, a lista continua limitada pela estrutura do
        // papel (getTeamViewScope(), LF-100264). O separador diz isso.
        if (!empty($scopeIds) && $network && !self::readsWholeNetwork(Auth::user())) {
            $drilldownLimited = true;
        }

        // Get Policy Statuses for team counts
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();

        $teamPolicies = fn () => Policy::whereIn('user_id', $scopeIds);

        // A policy is cancelled when it carries a cancel_date, NOT when its
        // policy_status_id says so. Only the manual cancellation screen writes
        // that status; the monthly Real Vida import writes cancel_date alone, so
        // 72 of the 115 cancelled policies still read "ativa". cancel_date is
        // also the field the commission engine, the API bar and the production
        // chart use — policy_status_id appears nowhere in app/Services/Commissions.
        $aprovadasCount = $this->applyDateRange(
            $teamPolicies()
                ->where('policy_status_id', $activeStatus->id ?? 0)
                ->whereNull('cancel_date'),
            'start_date',
            'team_policies'
        )->count();

        // Filtered by when they were cancelled, not by when they started — same
        // as the Pessoal tab, and what the counter's own tooltip promises.
        $canceladasCount = $this->applyDateRange(
            $teamPolicies()->whereNotNull('cancel_date'),
            'cancel_date',
            'team_policies'
        )->count();

        // Get Proposal Statuses
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();
        $pendingStatuses = ProposalStatus::insurancePendingIds();

        // Proposals belong to whoever created them; that is the column
        // User::proposals() and the Leads funnel already scope on.
        $teamProposals = fn () => Proposal::whereIn('creator_id', $scopeIds)
            ->where('business_sector_id', $insuranceSector->id ?? 0);

        $negadasCount = $this->applyDateRange(
            $teamProposals()->where('proposal_status_id', $refusedStatus->id ?? 0),
            'created_at',
            'team_insurance_proposals'
        )->count();

        // Date-filtered — same rule as the Pessoal tab, so the two tabs cannot
        // drift apart in what they count.
        $pendentesInsuranceCount = $this->applyDateRange(
            $teamProposals()->whereIn('proposal_status_id', $pendingStatuses),
            'created_at',
            'team_insurance_proposals'
        )->count();

        // FINANCIAMENTOS — same stages and date columns as the Pessoal tab, so
        // the two tabs cannot drift apart in what they count. See the
        // FUNDING_STAGES_* constants for why `stage` is used and not
        // proposal_status_id.
        $fundingSector = BusinessSector::where('slug', 'fundings')->first();

        $teamFundingProposals = fn () => $this->creditProposalsFor($scopeIds, $fundingSector->id ?? null);

        $efetuadasCount = $this->applyDateRange(
            DB::table('fundings')->whereIn('user_id', $scopeIds),
            'deed_date',
            'team_fundings'
        )->count();

        // Scheduled deeds are still proposals, so they have no deed_date yet —
        // filter them by submission date.
        $agendadasCount = $this->applyDateRange(
            $teamFundingProposals()->whereIn('stage', self::FUNDING_STAGES_SCHEDULED),
            'created_at',
            'team_fundings'
        )->count();

        // See deededAwaitingRegistration(): deeded, but the Direção Financeira has
        // not recorded the deed yet, so the amount is not yet in the system.
        $aguardamRegistoCount = $this->deededAwaitingRegistration($teamFundingProposals, 'team_fundings');

        $escrituradosCount = $this->applyDateRange(
            $teamFundingProposals()->whereIn('stage', self::FUNDING_STAGES_DEEDED),
            'created_at',
            'team_funding_proposals'
        )->count();

        // One counter per end state — see the Pessoal tab.
        $droppedCount = fn (string $stage) => $this->applyDateRange(
            $teamFundingProposals()->where('stage', $stage),
            'created_at',
            'team_funding_proposals'
        )->count();

        $descontinuadosCount = $droppedCount(self::FUNDING_STAGE_DISCONTINUED);
        $canceladosCount = $droppedCount(self::FUNDING_STAGE_CANCELLED);
        $recusadosRgpdCount = $droppedCount(self::FUNDING_STAGE_RGPD_REFUSED);

        // Anything not closed is still in flight — including stages added later
        // and rows with no stage yet, so nothing can silently disappear.
        $closedStages = array_merge(self::FUNDING_STAGES_DEEDED, self::FUNDING_STAGES_DROPPED);
        // Date-filtered — see the Pessoal tab. The "processos em curso" line
        // under the funding podium takes the same range, so the two keep saying
        // the same number.
        $pendentesFundingCount = $this->applyDateRange(
            $teamFundingProposals()
                ->where(fn ($q) => $q->whereNotIn('stage', $closedStages)->orWhereNull('stage')),
            'created_at',
            'team_funding_proposals'
        )->count();

        // The podium lists the people in the carousel, so in "com a equipa" it
        // ranks them by what their structures produced — a director's place is
        // his team's place. Totals come back per person and are then summed per
        // branch, which keeps it to one query per sector.
        //
        // With someone selected the podiums are hidden (Team.jsx), so the tree
        // walk is skipped: each member stands for themselves.
        $podiumBranches = $selectedMember === null
            ? $branches
            : ($memberIds ? array_combine($memberIds, array_map(fn ($id) => [$id], $memberIds)) : []);

        $podiumIds = $podiumBranches
            ? array_values(array_unique(array_merge(...array_values($podiumBranches))))
            : [];

        // Every card shows its own team size, including the ones not selected —
        // which is the same map as the podium's unless someone IS selected, and
        // then the rail still needs everybody's.
        $cardBranches = !$teamScope
            ? []
            : ($selectedMember === null ? $branches : $this->subtreeByRoot($memberIds));

        // Context for an empty funding podium. Counted over the same people as
        // the podium, so the line does not change when someone is picked in the
        // carousel.
        //
        // It takes the block's date range for one reason only: this line and
        // the "Pendentes" counter above it describe the same set, and when one
        // applied the month and the other did not the column read "0 pendentes"
        // over "17 em curso" — both true, and impossible to reconcile on screen.
        // They move together or not at all.
        $fundingInProgress = $this->applyDateRange(
            $this->creditProposalsFor($podiumIds, $fundingSector->id ?? null)
                ->where(fn ($q) => $q->whereNotIn('stage', $closedStages)->orWhereNull('stage')),
            'created_at',
            'team_funding_proposals'
        )->count();

        // The team ordered by production, per sector — NOT a "Top 3".
        //
        // The Pessoal tab's podium is a competition: the viewer against their
        // peers nationally, where they may or may not place. This is a different
        // question with the same faces as the carousel above it — "who on my team
        // is producing" — and a top-3 framing does not survive the real scale.
        // The largest actual team is 7 people and three of the four are 2–3, so a
        // "Top 3" was the whole team in a hat; over the last 12 months that
        // podium held fewer than three names in ten of them. So: every member,
        // ordered, plus a count of the ones with nothing.
        //
        // It also follows the block's own date range instead of being pinned to
        // the previous month. Each list sits directly under the counters for its
        // sector and now answers for the same window — the podium used to be the
        // only thing on this tab that ignored the period controls.
        $policyTotals = $this->applyDateRange(
            Policy::whereIn('user_id', $podiumIds)
                ->where('policy_status_id', $activeStatus->id ?? 0)
                ->whereNull('cancel_date'),
            'start_date',
            'team_policies'
        )
            ->selectRaw('user_id, SUM(base_api + complementary_api) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $fundingTotals = $this->applyDateRange(
            DB::table('fundings')->whereIn('user_id', $podiumIds),
            'deed_date',
            'team_fundings'
        )
            ->selectRaw('user_id, SUM(deed_amount) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        // Everyone in the carousel gets a total; the zeros are counted rather
        // than listed, so a quiet month reads as "4 de 7 sem produção" instead of
        // four rows of 0,00.
        $rankBranches = fn ($totals) => collect($podiumBranches)
            ->map(fn ($ids) => collect($ids)->sum(fn ($id) => (float) ($totals[$id] ?? 0)))
            ->sortDesc();

        $topSeguros = $rankBranches($policyTotals);
        $topFinanciamentos = $rankBranches($fundingTotals);

        // Rows for the listed people — the producers. Ordering is preserved from
        // the sort above.
        $produced = fn ($totals) => collect($totals)
            ->filter(fn ($total) => $total > 0)
            ->map(fn ($total, $id) => [
                'name' => $members->firstWhere('id', $id)?->name,
                'value' => round((float) $total, 2),
                'avatar' => $members->firstWhere('id', $id)?->photo,
            ])
            ->filter(fn ($row) => $row['name'] !== null)
            ->values()
            ->toArray();

        // Get production data for charts
        // Get date range filters from request for production charts
        $productionYearlyYear = request()->get('production_yearly_year', now()->year);
        // The insurance and funding yearly charts each own their own year, so
        // changing one does not silently re-fetch the other behind an unchanged
        // selector.
        $productionFundingYearlyYear = request()->get('production_funding_yearly_year', now()->year);
        $productionMonthlyMonth = request()->get('production_monthly_month', now()->month);
        $productionMonthlyYear = request()->get('production_monthly_year', now()->year);

        // Insurance: Yearly production (monthly totals for selected year) - for all team
        $yearlyProductionInsurance = $teamPolicies()
            ->where('policy_status_id', $activeStatus->id ?? 0)
            ->whereNull('cancel_date')
            ->whereYear('start_date', $productionYearlyYear)
            ->selectRaw('MONTH(start_date) as month, SUM(base_api + complementary_api) as total_api')
            ->groupBy(DB::raw('MONTH(start_date)'))
            ->pluck('total_api', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $yearlyProductionInsuranceArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $yearlyProductionInsuranceArray[] = round($yearlyProductionInsurance[$i] ?? 0, 2);
        }

        // The monthly series is still computed and sent even though the Equipa
        // tab no longer draws it — the design has one chart per column. Same
        // arrangement as the Pessoal tab, so switching the block back on is a
        // frontend-only change.
        $daysInSelectedMonth = Carbon::create($productionMonthlyYear, $productionMonthlyMonth, 1)->daysInMonth;
        $monthlyProductionInsurance = [];

        // Get policies by day for selected month
        $dailyProductionInsurance = $teamPolicies()
            ->where('policy_status_id', $activeStatus->id ?? 0)
            ->whereNull('cancel_date')
            ->whereYear('start_date', $productionMonthlyYear)
            ->whereMonth('start_date', $productionMonthlyMonth)
            ->selectRaw('DAY(start_date) as day, SUM(base_api + complementary_api) as total_api')
            ->groupBy(DB::raw('DAY(start_date)'))
            ->pluck('total_api', 'day')
            ->toArray();

        // Fill array with 0 for missing days (up to days in selected month)
        for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
            $monthlyProductionInsurance[] = round($dailyProductionInsurance[$i] ?? 0, 2);
        }

        // Funding: Yearly production (monthly totals for selected year) - for all team
        $yearlyProductionFunding = DB::table('fundings')
            ->whereIn('user_id', $scopeIds)
            ->whereYear('deed_date', $productionFundingYearlyYear)
            ->selectRaw('MONTH(deed_date) as month, SUM(deed_amount) as total_amount')
            ->groupBy(DB::raw('MONTH(deed_date)'))
            ->pluck('total_amount', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $yearlyProductionFundingArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $yearlyProductionFundingArray[] = round($yearlyProductionFunding[$i] ?? 0, 2);
        }

        // Funding: Get production data for charts - monthly (by day for selected month)
        $monthlyProductionFunding = [];

        // Get fundings by day for selected month
        $dailyProductionFunding = DB::table('fundings')
            ->whereIn('user_id', $scopeIds)
            ->whereYear('deed_date', $productionMonthlyYear)
            ->whereMonth('deed_date', $productionMonthlyMonth)
            ->selectRaw('DAY(deed_date) as day, SUM(deed_amount) as total_amount')
            ->groupBy(DB::raw('DAY(deed_date)'))
            ->pluck('total_amount', 'day')
            ->toArray();

        // Fill array with 0 for missing days (up to days in selected month)
        for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
            $monthlyProductionFunding[] = round($dailyProductionFunding[$i] ?? 0, 2);
        }

        // No wallet or funding bar here: both measure the viewer's own targets
        // and belong on the Pessoal tab. This tab reports on other people.
        return [
            'policies' => [
                'aprovadas' => $aprovadasCount,
                'canceladas' => $canceladasCount,
                // So each counter can open the list already filtered to the very
                // status it counted, instead of dropping the user on the lot.
                'active_status_id' => $activeStatus->id ?? null,
                'cancelled_status_id' => $cancelledStatus->id ?? null,
            ],
            'proposals_insurance' => [
                'negadas' => $negadasCount,
                'pendentes' => $pendentesInsuranceCount,
                // "Pendentes" spans several statuses and the list filters by a
                // single one, so only "Negadas" can be carried across.
                'refused_status_id' => $refusedStatus->id ?? null,
            ],
            'fundings' => [
                'efetuadas' => $efetuadasCount,
                'agendadas' => $agendadasCount,
                // Deeded but not yet registered by the Direção Financeira; explains
                // why they count under Escriturados but not here.
                'aguardam_registo' => $aguardamRegistoCount,
                'aguardam_registo_route' => $this->registrationQueueRoute(),
            ],
            'proposals_funding' => [
                'escriturados' => $escrituradosCount,
                'descontinuados' => $descontinuadosCount,
                'cancelados' => $canceladosCount,
                'recusados_rgpd' => $recusadosRgpdCount,
                'pendentes' => $pendentesFundingCount
            ],
            // Consumed by TeamProduction, which reads teamProduction[sector].
            // Deliberately NOT called topWorkers: that key feeds the Pessoal
            // tab's podium, a national competition between peers, and having one
            // name for both is what made the two screens look like the same
            // thing when they answer different questions.
            'teamProduction' => [
                'seguros' => $produced($topSeguros),
                'financiamentos' => $produced($topFinanciamentos),
                // How many of the carousel had nothing in the period. Listing
                // them as 0,00 rows buried the ones actually producing.
                'idle' => [
                    'seguros' => $topSeguros->filter(fn ($total) => $total <= 0)->count(),
                    'financiamentos' => $topFinanciamentos->filter(fn ($total) => $total <= 0)->count(),
                ],
                // The list follows the Individual / Com equipa switch, which is a
                // screenful above it. It says which one it is on, so the change
                // in the figures is never unexplained...
                'scope' => $teamScope ? 'team' : 'personal',
                // ...but only names it when the switch is actually on screen. A
                // Diretor de Equipa's carousel is consultants, nobody has a team
                // under them, so the switch is not offered — and naming
                // "Individual" there names a mode the viewer can never change.
                'scope_available' => $scopeAvailable,
                // Softens an empty funding list: deeds are rare, so it is usually
                // empty even for teams with credit work under way.
                'funding_in_progress' => $fundingInProgress,
            ],
            'team' => [
                'members' => $members->map(fn ($member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'photo' => $member->photo,
                    // LF-100342 — os papéis administrativos também entram na
                    // estrutura; sem rótulo próprio aqui, usam o nome do papel.
                    'role' => self::ROLE_LABELS[$member->roles->first()?->name]
                        ?? ($member->roles->first()?->display_name ?? ''),
                    // O próprio observador, no seu separador Equipa (o cartão
                    // diz «Tu»). Nunca nos separadores de ramo/rede.
                    'is_viewer' => $teamScope && $member->id === Auth::id(),
                    // How many people this card is carrying on the Equipa tab
                    // (null on the branch and network tabs, which count each
                    // person alone), so the «Inclui a estrutura» chip is not
                    // taken on faith.
                    'team_size' => $teamScope
                        ? max(0, count($cardBranches[$member->id] ?? [$member->id]) - 1)
                        : null,
                ])->values()->toArray(),
                'selected' => $selectedMember,
                'scope' => $teamScope ? 'team' : 'personal',
                'scope_available' => $scopeAvailable,
                // True when "Mais >>" opens a list SHORTER than the counter it
                // sits under, because the destination narrows by
                // getTeamViewScope() and this tab does not. See $drilldownLimited
                // above and LF-100264 — the tab says so instead of pretending.
                'drilldown_limited' => $drilldownLimited,
                // What to call these people in a sentence ("os diretores de
                // equipa"). Plurals in Portuguese are not a suffix rule —
                // "diretor distrital júnior" pluralises in two words — so the
                // table lives in one place and the tab reads it.
                // LF-1374 — whether these people are the WHOLE network (every
                // holder of the role in the company) rather than the viewer's
                // branch. The tab words its heading and every ⓘ with it: "de
                // todos os consultores da L&F" is a different claim from "da
                // equipa", and the Coordenador Nacional has to be able to tell
                // which one the number is making.
                'network' => $network,
                // Which role this tab is about, so a "Mais >>" can say "every
                // consultant" in one word instead of listing 377 ids. The link
                // carries scope=network + this; the server resolves it back to
                // the same people (ProposalsController::networkScopeIds). The
                // enumerated form was 4 478 characters on a staging with 20
                // consultants' worth of ids — 55% of nginx's 8 KB default, and
                // broken outright somewhere above ~700 consultants.
                'network_role' => $network ? $networkRole : null,
                'members_noun' => \App\Services\TeamFilterLabel::noun(
                    $members->pluck('roles')->flatten()->pluck('name')->unique()->count() === 1
                        ? $members->first()?->roles->first()?->name
                        : null
                ) ?? 'membros da equipa',
                // The ids the counters were actually built from, so a "Mais >>"
                // opens a list of exactly what was counted — in either scope, and
                // whether or not someone is picked.
                'scope_ids' => $scopeIds,
                // Who those ids grew from. Used only to word the narrowing on the
                // destination page ("3 diretores de equipa", and whether their
                // teams came along); never to filter.
                'roots' => array_values($roots),
            ],
            'production' => [
                'insurance' => [
                    'yearly' => $yearlyProductionInsuranceArray,
                    'monthly' => $monthlyProductionInsurance
                ],
                'funding' => [
                    'yearly' => $yearlyProductionFundingArray,
                    'monthly' => $monthlyProductionFunding
                ],
                // Keep backward compatibility
                'yearly' => $yearlyProductionInsuranceArray,
                'monthly' => $monthlyProductionInsurance
            ]
        ];
    }

    /**
     * Render the shared Equipa tab under one of its references.
     */
    private function renderTeamDashboard($members, string $reference, bool $network = false, ?string $networkRole = null)
    {
        $user_role = str_replace(' ', '', Auth::user()->getRoleNames()->first());

        return Inertia::render('Dashboard/Index', [
            'role' => $user_role,
            'reference' => $reference,
            'resultados' => $this->buildTeamPayload($members, $network, $networkRole),
        ]);
    }

    /**
     * Roles whose dashboard actually renders each team tab.
     *
     * Taken from the NavButtons the role's dashboard component draws: the
     * Equipa tab exists on TeamDirectorDashboard, JuniorDistrictDirectorDashboard
     * and CEODashboard; the C's / DE's / DDJ's tabs on CoordinatorDashboard,
     * NationalCoordinatorDashboard and CEODashboard.
     *
     * The Coordenadora Administrativa's «Produção» tab used to be this one —
     * her direct subordinates, of which she has none, so it rendered an empty
     * carousel over zeros. Since LF-1375 it is the company-wide Produção tab
     * (dashboard.production), the same the Financeira sees.
     *
     * LF-100124 — as listas mudaram de casa: vivem agora no mapa por rota do
     * middleware DashboardAccess, que gateia TODO o grupo /painel/*. Ler de lá
     * mantém uma verdade só; este método fica como defesa em profundidade.
     */
    private static function teamTabRoles(string $reference): array
    {
        return DashboardAccess::ROUTE_ROLES['dashboard.' . $reference] ?? [];
    }

    /**
     * Send back anyone whose dashboard has no such tab.
     *
     * These routes had no role check: a Consultant typing /painel/equipa got a
     * blank screen — the tabs with none selected and no content — because their
     * dashboard component has no Equipa tab to render. The payload was still
     * built and shipped, so a Consultant who (through the supervisor_id mess)
     * has people under them would have had team data delivered to the browser.
     */
    private function guardTeamTab(string $reference)
    {
        if (self::canOpenTeamTab(Auth::user(), $reference)) {
            return null;
        }

        return redirect()->route('dashboard');
    }

    /**
     * LF-100338 — a mesma pergunta que guardTeamTab() faz, para a página
     * inicial: o cartão «Dashboard Comercial» (/painel/equipa) só é desenhado
     * a quem o separador abre (routeAccess.dashboardTeam).
     */
    public static function canOpenTeamTab(?User $user, string $reference): bool
    {
        // hasAnyRole() e não getRoleNames()->first(): o middleware
        // DashboardAccess decide com a primeira e este método decidia com a
        // segunda, o que dava DOIS resultados a partir da MESMA lista. Um CEO
        // que também fosse Consultor(a) ou Gestor(a) de Crédito passava o
        // middleware e era mandado embora aqui, porque ->first() colapsa o
        // utilizador ao papel que calhou ser gravado primeiro. hasAnyRole([])
        // é falso, portanto a recusa por omissão mantém-se.
        // LF-100124 (merge com o LF-100338): guardTeamTab() e o cartão da
        // página inicial (routeAccess.dashboardTeam) fazem a MESMA pergunta,
        // e a lista vem do mapa do middleware — uma verdade só para os três.
        return $user !== null && $user->hasAnyRole(self::teamTabRoles($reference));
    }

    /**
     * LF-100309 — o papel que o separador Equipa mostra quando a definição
     * «âmbito de visibilidade por papel» dá a rede inteira a um DE ou a um DDJ:
     * o nível imediatamente abaixo, em toda a empresa. É o mesmo desenho (e o
     * mesmo caminho de código) que os separadores C's / DE's do Coordenador
     * Nacional já usam para a rede (LF-1374).
     */
    private const WHOLE_NETWORK_TEAM_ROLE = [
        'TeamDirector' => 'Consultant',
        'JuniorDistrictDirector' => 'TeamDirector',
    ];

    public function team()
    {
        if ($redirect = $this->guardTeamTab('team')) {
            return $redirect;
        }

        $user = Auth::user();
        $role = $user->getRoleNames()->first();

        // LF-100309 — quem decide se o DE / DDJ vê a própria equipa ou a rede é
        // a definição de backoffice (VisibilityScope), a mesma que o
        // organograma e os candidatos leem. Por omissão: a própria equipa, que
        // é o que este separador sempre mostrou. O CEO não passa por aqui.
        //
        // Pela definição DO PAPEL do separador, não pela união de papéis: um DE
        // que também é Formador (ou CN) via, com a definição por omissão, a
        // rede de consultores aqui — e o separador deixava de ser «o de antes»
        // (revisão do PR #384).
        if (isset(self::WHOLE_NETWORK_TEAM_ROLE[$role])
            && VisibilityScope::settingFor($role) === VisibilityScope::WHOLE_NETWORK) {
            $networkRole = self::WHOLE_NETWORK_TEAM_ROLE[$role];

            return $this->renderTeamDashboard($this->networkMembers($networkRole), 'team', true, $networkRole);
        }

        return $this->renderTeamDashboard($this->teamMembers($user), 'team');
    }

    public function ddjs()
    {
        if ($redirect = $this->guardTeamTab('ddjs')) {
            return $redirect;
        }

        [$members, $network] = $this->tabMembers(Auth::user(), 'JuniorDistrictDirector');

        return $this->renderTeamDashboard($members, 'ddjs', $network, 'JuniorDistrictDirector');
    }

    public function des()
    {
        if ($redirect = $this->guardTeamTab('des')) {
            return $redirect;
        }

        [$members, $network] = $this->tabMembers(Auth::user(), 'TeamDirector');

        return $this->renderTeamDashboard($members, 'des', $network, 'TeamDirector');
    }

    public function cs()
    {
        if ($redirect = $this->guardTeamTab('cs')) {
            return $redirect;
        }

        [$members, $network] = $this->tabMembers(Auth::user(), 'Consultant');

        return $this->renderTeamDashboard($members, 'cs', $network, 'Consultant');
    }

    /**
     * Roles whose dashboard draws no Pagamentos tab and must not reach the
     * route by hand (LF-1375: payments are the CEO's and the Financeira's —
     * theirs are the only two components that render `reference = payments`).
     *
     * Narrow on purpose, like CHARGES_HIDDEN_ROLES: it names the role the
     * client took the area away from rather than flipping every other role's
     * URL over in the same breath. For the Administrativa the page answered
     * 200 with nothing but the tab bar and a payload of zeros: a navigable
     * URL that shows nothing. (Not "harmless because empty" — payments()
     * applies no role or user filter at all, which is the point of the
     * paragraph below.)
     *
     * NOT AUTHORIZATION. This list (like CHARGES_HIDDEN_ROLES and
     * ANALYSE_WITHOUT_EMISSIONS_ROLES) says what a role's dashboard SHOWS, not
     * what it may reach: the /painel group carries no role middleware, so any
     * authenticated account can still fetch /painel/pagamentos and read the
     * company payments payload out of the Inertia props, and production()
     * never authorizes ?user_id=. Adding a role here hides an area; it does
     * not protect one. The real guard — role middleware on the /painel group
     * and authorization of ?user_id= — is LF-100124 (PR #290), already open.
     */
    private const PAYMENTS_HIDDEN_ROLES = ['AdministrativeCoordinator'];

    public function payments()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // LF-1376 (proposta, atrás de Features::experimental): com a flag
        // ligada estes quatro separadores deixam de fazer parte do painel da
        // Financeira. Um URL antigo (ou um favorito) passa a aterrar no
        // separador que os substituiu, em vez de num painel que a barra de
        // separadores já não oferece. O CEO mantém-nos.
        if ($this->financialTabRetired($user_role, 'payments')) {
            return redirect()->route('dashboard.close');
        }

        if (in_array($user_role, self::PAYMENTS_HIDDEN_ROLES, true)) {
            return redirect()->route('dashboard');
        }

        $currentYear = now()->year;
        $currentMonth = now()->month;
        $previousMonth = $currentMonth > 1 ? $currentMonth - 1 : 12;
        $previousYear = $currentMonth > 1 ? $currentYear : $currentYear - 1;

        // Get total expenses (commissions + salaries) for current month
        $totalGastosCommissions = CommissionPolicy::whereHas('commission', function($query) use ($currentYear, $currentMonth) {
                $query->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->sum('total_commission');

        $totalGastosSalaries = SalaryPayment::where('year', $currentYear)
            ->where('month', $currentMonth)
            ->sum('amount');

        $totalGastos = $totalGastosCommissions + $totalGastosSalaries;

        // Get last month expenses
        $ultimoMesCommissions = CommissionPolicy::whereHas('commission', function($query) use ($previousYear, $previousMonth) {
                $query->where('year', $previousYear)
                      ->where('month', $previousMonth);
            })
            ->sum('total_commission');

        $ultimoMesSalaries = SalaryPayment::where('year', $previousYear)
            ->where('month', $previousMonth)
            ->sum('amount');

        $ultimoMes = $ultimoMesCommissions + $ultimoMesSalaries;

        // O mês ANTES do último, só para a variação do cartão «Último mês».
        $penultimoMonth = $previousMonth > 1 ? $previousMonth - 1 : 12;
        $penultimoYear = $previousMonth > 1 ? $previousYear : $previousYear - 1;

        $penultimoMes = CommissionPolicy::whereHas('commission', function($query) use ($penultimoYear, $penultimoMonth) {
                $query->where('year', $penultimoYear)
                      ->where('month', $penultimoMonth);
            })
            ->sum('total_commission')
            + SalaryPayment::where('year', $penultimoYear)
                ->where('month', $penultimoMonth)
                ->sum('amount');

        // ATENÇÃO — «Objetivo Mensal» NÃO é um objetivo definido pela L&F: é o
        // mês passado + 10%, escolhido como exemplo quando o ecrã foi feito
        // («using last month * 1.1 as example»). Não existe em lado nenhum uma
        // meta de gastos configurável — commission_settings só tem metas de
        // produção (carteira e financiamentos). O tooltip do cartão diz isto
        // por extenso, para o número não ser lido como uma decisão da empresa.
        // Ver perguntas de produto em docs/dashboards/financeira.md.
        $objetivoMensal = $ultimoMes * 1.1;

        // Calculate variations
        $variacaoGastos = $ultimoMes > 0
            ? round((($totalGastos - $ultimoMes) / $ultimoMes) * 100, 1)
            : ($totalGastos > 0 ? 100 : 0);

        // LF-1376 — era uma cópia exata de $variacaoGastos (este mês vs o mês
        // passado) impressa debaixo do cartão «Último mês» com a legenda «vs
        // mês passado», ou seja o mês passado comparado consigo próprio. Passa
        // a ser o que a legenda promete: o último mês contra o anterior a ele.
        $variacaoUltimoMes = $penultimoMes > 0
            ? round((($ultimoMes - $penultimoMes) / $penultimoMes) * 100, 1)
            : ($ultimoMes > 0 ? 100 : 0);

        $variacaoObjetivo = $objetivoMensal > 0
            ? round((($totalGastos - $objetivoMensal) / $objetivoMensal) * 100, 1)
            : ($totalGastos > 0 ? 100 : 0);

        // Get policy payment statuses
        $paidStatus = 'paid';
        $overdueStatus = 'overdue';
        $pendingStatus = 'pending_cancellation';

        // Pagamentos Grupo Interno - policies with payment_status
        $grupoInternoAprovadas = PolicyPayment::where('payment_status', $paidStatus)
            ->whereYear('payment_date', $currentYear)
            ->whereMonth('payment_date', $currentMonth)
            ->count();

        $grupoInternoEmFalta = PolicyPayment::where('payment_status', $overdueStatus)
            ->whereYear('due_date', $currentYear)
            ->whereMonth('due_date', $currentMonth)
            ->count();

        // LF-1376 — por `due_date`, não por `payment_date`. Um recibo em
        // processo de anulação nunca foi pago, por isso `payment_date` é NULL
        // em todos eles (54 de 54 na base de dev) e o cartão dava zero
        // permanentemente, independentemente do mês. A data que estes recibos
        // têm é a de vencimento — a mesma por que «Em falta» já filtrava.
        $grupoInternoPendentes = PolicyPayment::where('payment_status', $pendingStatus)
            ->whereYear('due_date', $currentYear)
            ->whereMonth('due_date', $currentMonth)
            ->count();

        // Pagamentos de Comissões - commission policies
        $paidCommissionStatus = CommissionStatus::where('slug', 'paid')->first();
        $pendingCommissionStatus = CommissionStatus::where('slug', 'pending-payment')->first();
        $pendingReceiptStatus = CommissionStatus::where('slug', 'pending-receipt')->first();

        $comissoesAprovadas = CommissionPolicy::whereHas('commission', function($query) use ($paidCommissionStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $paidCommissionStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->count();

        $comissoesEmFalta = CommissionPolicy::whereHas('commission', function($query) use ($pendingCommissionStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $pendingCommissionStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->count();

        $comissoesPendentes = CommissionPolicy::whereHas('commission', function($query) use ($pendingReceiptStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $pendingReceiptStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->count();

        // Pagamentos de Carteiras - wallet payments (type WP or WT)
        $carteirasAprovadas = CommissionPolicy::whereIn('type', ['WP', 'WT'])
            ->whereHas('commission', function($query) use ($paidCommissionStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $paidCommissionStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->count();

        $carteirasEmFalta = CommissionPolicy::whereIn('type', ['WP', 'WT'])
            ->whereHas('commission', function($query) use ($pendingCommissionStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $pendingCommissionStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->count();

        $carteirasPendentes = CommissionPolicy::whereIn('type', ['WP', 'WT'])
            ->whereHas('commission', function($query) use ($pendingReceiptStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $pendingReceiptStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->count();

        // Get profit/loss data - calculate from payments vs commissions
        $totalIncome = PolicyPayment::where('payment_status', $paidStatus)
            ->whereYear('payment_date', $currentYear)
            ->whereMonth('payment_date', $currentMonth)
            ->sum('premium_total');

        $totalExpenses = $totalGastos;
        $netProfit = $totalIncome - $totalExpenses;

        // Create profit/loss chart data
        $lucrosLabels = ['Receitas', 'Despesas', 'Lucro Líquido'];
        $lucrosValues = [
            round($totalIncome, 2),
            round($totalExpenses, 2),
            round($netProfit, 2)
        ];
        $lucrosValueMax = max($lucrosValues);

        // Get vouchers entregues (top users by commission received) - simplified
        $vouchersEntregues = CommissionPolicy::whereHas('commission', function($query) use ($paidCommissionStatus, $currentYear, $currentMonth) {
                $query->where('commission_status_id', $paidCommissionStatus->id ?? 0)
                      ->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->with('user')
            ->get()
            ->groupBy('user_id')
            ->map(function($policies, $userId) {
                $user = $policies->first()->user;
                $totalValue = $policies->sum('total_commission');
                return [
                    'name' => $user->name ?? 'N/A',
                    'value' => round($totalValue, 2),
                    'avatar' => $user->photo ?? null
                ];
            })
            ->sortByDesc('value')
            ->take(10)
            ->values()
            ->toArray();

        $resultados = [
            'payments' => [
                'totalGastos' => round($totalGastos, 2),
                'ultimoMes' => round($ultimoMes, 2),
                'objetivoMensal' => round($objetivoMensal, 2),
                'variacaoGastos' => $variacaoGastos,
                'variacaoUltimoMes' => $variacaoUltimoMes,
                'variacaoObjetivo' => $variacaoObjetivo,
                'grupoInterno' => [
                    'aprovadas' => $grupoInternoAprovadas,
                    'emFalta' => $grupoInternoEmFalta,
                    'pendentes' => $grupoInternoPendentes
                ],
                'comissoes' => [
                    'aprovadas' => $comissoesAprovadas,
                    'emFalta' => $comissoesEmFalta,
                    'pendentes' => $comissoesPendentes
                ],
                'carteiras' => [
                    'aprovadas' => $carteirasAprovadas,
                    'emFalta' => $carteirasEmFalta,
                    'pendentes' => $carteirasPendentes
                ],
                'lucros' => [
                    'labels' => $lucrosLabels,
                    'values' => $lucrosValues,
                    'valueMax' => $lucrosValueMax,
                    'colors' => [
                        'titleColor' => '#222',
                        'primary' => '#00a4df',
                        'secondary' => '#F9F9F9',
                        'red' => '#FF0000'
                    ]
                ],
                'vouchersEntregues' => $vouchersEntregues
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'payments',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function expenses()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // LF-1376 (proposta, atrás de Features::experimental): com a flag
        // ligada estes quatro separadores deixam de fazer parte do painel da
        // Financeira. Um URL antigo (ou um favorito) passa a aterrar no
        // separador que os substituiu, em vez de num painel que a barra de
        // separadores já não oferece. O CEO mantém-nos.
        if ($this->financialTabRetired($user_role, 'expenses')) {
            return redirect()->route('dashboard.close');
        }

        $currentYear = now()->year;
        $currentMonth = now()->month;
        $previousMonth = $currentMonth > 1 ? $currentMonth - 1 : 12;
        $previousYear = $currentMonth > 1 ? $currentYear : $currentYear - 1;

        // Get commission expenses by month for current year (despesas)
        $despesas = CommissionPolicy::whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            // Mês = commissions.month, nunca MONTH(created_at) (ver contracts()).
            ->selectRaw('commissions.month as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('commissions.month')
            ->pluck('total', 'month')
            ->toArray();

        // Get income by month for current year (entradas)
        $entradas = PolicyPayment::where('payment_status', 'paid')
            ->whereYear('payment_date', $currentYear)
            ->selectRaw('MONTH(payment_date) as month, SUM(premium_total) as total')
            ->groupBy(DB::raw('MONTH(payment_date)'))
            ->pluck('total', 'month')
            ->toArray();

        // Get cancelled commission expenses by month for current year
        $cancelledExpenses = CommissionPolicy::where('status', 'C')
            ->whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            // Mês = commissions.month, nunca MONTH(created_at) (ver contracts()).
            ->selectRaw('commissions.month as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('commissions.month')
            ->pluck('total', 'month')
            ->toArray();

        // Fill arrays with 0 for missing months
        $expensesArray = [];
        $entradasArray = [];
        $cancelledArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $expensesArray[] = round($despesas[$i] ?? 0, 2);
            $entradasArray[] = round($entradas[$i] ?? 0, 2);
            $cancelledArray[] = round($cancelledExpenses[$i] ?? 0, 2);
        }

        // Get financial totals for current month
        // Include commissions
        $totalGastosCommissions = CommissionPolicy::whereHas('commission', function($query) use ($currentYear, $currentMonth) {
                $query->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->sum('total_commission');

        // Include salary payments
        $totalGastosSalaries = SalaryPayment::where('year', $currentYear)
            ->where('month', $currentMonth)
            ->sum('amount');

        $totalGastos = $totalGastosCommissions + $totalGastosSalaries;

        $totalEntradas = PolicyPayment::where('payment_status', 'paid')
            ->whereYear('payment_date', $currentYear)
            ->whereMonth('payment_date', $currentMonth)
            ->sum('premium_total');

        // Get previous month values for comparison
        $totalGastosAnteriorCommissions = CommissionPolicy::whereHas('commission', function($query) use ($previousYear, $previousMonth) {
                $query->where('year', $previousYear)
                      ->where('month', $previousMonth);
            })
            ->sum('total_commission');

        $totalGastosAnteriorSalaries = SalaryPayment::where('year', $previousYear)
            ->where('month', $previousMonth)
            ->sum('amount');

        $totalGastosAnterior = $totalGastosAnteriorCommissions + $totalGastosAnteriorSalaries;

        $totalEntradasAnterior = PolicyPayment::where('payment_status', 'paid')
            ->whereYear('payment_date', $previousYear)
            ->whereMonth('payment_date', $previousMonth)
            ->sum('premium_total');

        // Calculate variations
        $variacaoGastos = $totalGastosAnterior > 0
            ? round((($totalGastos - $totalGastosAnterior) / $totalGastosAnterior) * 100, 1)
            : ($totalGastos > 0 ? 100 : 0);

        $variacaoEntradas = $totalEntradasAnterior > 0
            ? round((($totalEntradas - $totalEntradasAnterior) / $totalEntradasAnterior) * 100, 1)
            : ($totalEntradas > 0 ? 100 : 0);

        // Get expense items grouped by commission type and salary payments
        $expenseItems = CommissionPolicy::whereHas('commission', function($query) use ($currentYear, $currentMonth) {
                $query->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->selectRaw('type, SUM(total_commission) as total')
            ->groupBy('type')
            ->get()
            ->map(function($item) {
                $typeNames = [
                    'T' => 'Comissões Equipa',
                    'P' => 'Comissões Pessoais',
                    'WT' => 'Carteira Equipa',
                    'WP' => 'Carteira Pessoal'
                ];
                return [
                    'text' => $typeNames[$item->type] ?? 'Outros',
                    'value' => round($item->total, 2),
                    'icon' => null // Frontend will handle icons
                ];
            })
            ->toArray();

        // Add salary payments as expense item
        $salaryTotal = SalaryPayment::where('year', $currentYear)
            ->where('month', $currentMonth)
            ->sum('amount');

        if ($salaryTotal > 0) {
            $expenseItems[] = [
                'text' => 'Salários Internos',
                'value' => round($salaryTotal, 2),
                'icon' => null
            ];
        }

        // Sort by value descending and take top 8
        usort($expenseItems, function($a, $b) {
            return $b['value'] <=> $a['value'];
        });
        $expenseItems = array_slice($expenseItems, 0, 8);

        // Get most expensive expenses (top 4 by commission amount + salary payments)
        $maisCaras = CommissionPolicy::whereHas('commission', function($query) use ($currentYear, $currentMonth) {
                $query->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->with('user')
            ->get()
            ->map(function($item) {
                return [
                    'text' => $item->user->name ?? 'N/A',
                    'value' => round($item->total_commission, 2),
                    'icon' => null // Frontend will handle icons
                ];
            })
            ->toArray();

        // Add salary payments grouped by user
        $salaryPaymentsByUser = SalaryPayment::where('year', $currentYear)
            ->where('month', $currentMonth)
            ->with('user')
            ->get()
            ->groupBy('user_id')
            ->map(function($payments, $userId) {
                return [
                    'text' => $payments->first()->user->name ?? 'N/A',
                    'value' => round($payments->sum('amount'), 2),
                    'icon' => null
                ];
            })
            ->values()
            ->toArray();

        $maisCaras = array_merge($maisCaras, $salaryPaymentsByUser);

        // Sort by value descending and take top 4
        usort($maisCaras, function($a, $b) {
            return $b['value'] <=> $a['value'];
        });
        $maisCaras = array_slice($maisCaras, 0, 4);

        $resultados = [
            'dash' => [
                'cancelados' => $cancelledArray,
                'recuperados' => $expensesArray,
                'entradas' => $entradasArray,
                'despesas' => $expensesArray,
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'financial' => [
                'totalGastos' => round($totalGastos, 2),
                'totalEntradas' => round($totalEntradas, 2),
                'variacaoGastos' => $variacaoGastos,
                'variacaoEntradas' => $variacaoEntradas
            ],
            'expenses' => [
                'items' => $expenseItems,
                'maisCaras' => $maisCaras
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'expenses',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function total()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // LF-1376 (proposta, atrás de Features::experimental): com a flag
        // ligada estes quatro separadores deixam de fazer parte do painel da
        // Financeira. Um URL antigo (ou um favorito) passa a aterrar no
        // separador que os substituiu, em vez de num painel que a barra de
        // separadores já não oferece. O CEO mantém-nos.
        if ($this->financialTabRetired($user_role, 'total')) {
            return redirect()->route('dashboard.close');
        }

        $currentYear = now()->year;
        $currentMonth = now()->month;
        $previousMonth = $currentMonth > 1 ? $currentMonth - 1 : 12;
        $previousYear = $currentMonth > 1 ? $currentYear : $currentYear - 1;

        // Get chart data - gastosInternos (internal expenses: commissions + salaries) and recuperados (recovered/income) by month
        // Internal expenses = commissions for internos + salary payments
        $gastosInternosCommissions = CommissionPolicy::whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            ->whereHas('user', function($query) {
                $query->where('is_interno', true);
            })
            // Mês = commissions.month, nunca MONTH(created_at) (ver contracts()).
            ->selectRaw('commissions.month as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('commissions.month')
            ->pluck('total', 'month')
            ->toArray();

        // Get salary payments by month
        $gastosInternosSalaries = SalaryPayment::where('year', $currentYear)
            ->selectRaw('month, SUM(amount) as total')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        // Combine commissions and salaries for internos
        $gastosInternos = [];
        for ($i = 1; $i <= 12; $i++) {
            $gastosInternos[$i] = ($gastosInternosCommissions[$i] ?? 0) + ($gastosInternosSalaries[$i] ?? 0);
        }

        $recuperados = PolicyPayment::where('payment_status', 'paid')
            ->whereYear('payment_date', $currentYear)
            ->selectRaw('MONTH(payment_date) as month, SUM(premium_total) as total')
            ->groupBy(DB::raw('MONTH(payment_date)'))
            ->pluck('total', 'month')
            ->toArray();

        // Fill arrays with 0 for missing months
        $gastosInternosArray = [];
        $recuperadosArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $gastosInternosArray[] = round($gastosInternos[$i] ?? 0, 2);
            $recuperadosArray[] = round($recuperados[$i] ?? 0, 2);
        }

        // Get financial metrics for current month
        $entradasMes = PolicyPayment::where('payment_status', 'paid')
            ->whereYear('payment_date', $currentYear)
            ->whereMonth('payment_date', $currentMonth)
            ->sum('premium_total');

        // Include both commissions and salary payments in expenses
        $gastosMesCommissions = CommissionPolicy::whereHas('commission', function($query) use ($currentYear, $currentMonth) {
                $query->where('year', $currentYear)
                      ->where('month', $currentMonth);
            })
            ->sum('total_commission');

        $gastosMesSalaries = SalaryPayment::where('year', $currentYear)
            ->where('month', $currentMonth)
            ->sum('amount');

        $gastosMes = $gastosMesCommissions + $gastosMesSalaries;

        // Get previous month values for comparison
        $entradasMesAnterior = PolicyPayment::where('payment_status', 'paid')
            ->whereYear('payment_date', $previousYear)
            ->whereMonth('payment_date', $previousMonth)
            ->sum('premium_total');

        $gastosMesAnteriorCommissions = CommissionPolicy::whereHas('commission', function($query) use ($previousYear, $previousMonth) {
                $query->where('year', $previousYear)
                      ->where('month', $previousMonth);
            })
            ->sum('total_commission');

        $gastosMesAnteriorSalaries = SalaryPayment::where('year', $previousYear)
            ->where('month', $previousMonth)
            ->sum('amount');

        $gastosMesAnterior = $gastosMesAnteriorCommissions + $gastosMesAnteriorSalaries;

        // Calculate variations
        $variacaoEntradas = $entradasMesAnterior > 0
            ? round((($entradasMes - $entradasMesAnterior) / $entradasMesAnterior) * 100, 1)
            : ($entradasMes > 0 ? 100 : 0);

        $variacaoGastos = $gastosMesAnterior > 0
            ? round((($gastosMes - $gastosMesAnterior) / $gastosMesAnterior) * 100, 1)
            : ($gastosMes > 0 ? 100 : 0);

        $resultados = [
            'dash' => [
                'gastosInternos' => $gastosInternosArray,
                'recuperados' => $recuperadosArray,
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'financial' => [
                'entradasMes' => round($entradasMes, 2),
                'gastosMes' => round($gastosMes, 2),
                'variacaoEntradas' => $variacaoEntradas,
                'variacaoGastos' => $variacaoGastos
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'total',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    /**
     * Back-office roles whose Cobranças tab shows the whole company, as it
     * always has. Everyone else sees the book the Apólices em Risco page
     * gives them (scopeFor): own portfolio, or own + team for directors.
     */
    private const CHARGES_COMPANY_WIDE_ROLES = ['CEO', 'FinancialDirector'];

    /**
     * Roles whose dashboard has no Cobranças tab at all (LF-1375, decision 6
     * of 20/09: collections stay with the CEO and the Financeira). Typing the
     * URL sends them home instead of shipping the whole company's receipts to
     * a screen with nothing to draw them.
     *
     * Presentation, not authorization — see the note on PAYMENTS_HIDDEN_ROLES.
     */
    private const CHARGES_HIDDEN_ROLES = [
        'AdministrativeCoordinator',
        // LF-1485 — o painel da coordenação (Coordenador, Nacional, Norte, Sul)
        // não desenha o separador «Cobranças», mas /painel/cobrancas respondia
        // 200 com a página vazia. Vai para casa como os outros separadores
        // fechados.
        'Coordinator',
        'NationalCoordinator',
        'NorthCoordinator',
        'SouthCoordinator',
        // Idem: nem o painel do Marketing nem o do Super Gestor de Crédito
        // desenham o separador (Pages/Dashboard/Index.jsx), e o do Marketing
        // ignora `reference`, por isso a rota dava 200 com o painel errado.
        'MarketingDirector',
        'CreditManager',
    ];

    /**
     * The Cobranças tab: the collection cycle read from the Real Vida
     * snapshot — the same scope and queries as the Apólices em Risco page,
     * so the two screens always agree. One design for every role; only the
     * scope changes. This replaced the commission-table figures the old
     * ChargesPanel showed (unscoped, and with placeholder receipt counts).
     */
    /**
     * Whose books the Cobranças figures cover, worded for a tooltip.
     *
     * Mirrors leads()'s `scope_label`: same three cases, same shape, so the two
     * tabs of the same dashboard describe their scope in the same way.
     *
     * @param int[]|null $ownerIds  null = every book in the company.
     */
    private function chargesScopeLabel(?array $ownerIds): string
    {
        if ($ownerIds === null) {
            return 'de toda a carteira da L&F';
        }

        if (count($ownerIds) <= 1) {
            return 'só das apólices de que és consultor';
        }

        // "(N pessoas)" glued to "a tua equipa" reads as N people BESIDES
        // the viewer, and N counts the viewer. leads()'s label does not have
        // the problem because it opens with "Tu e"; here "ao todo" closes it.
        return 'das apólices da tua carteira e das da tua equipa (' . count($ownerIds) . ' pessoas ao todo)';
    }

    public function charges(AtRiskPolicyService $atRisk)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // Same wall as the reminders routes (insurance.access middleware):
        // the snapshot is insurance data, so credit-only accounts get 404.
        abort_unless($user->can_access_insurance, 404);

        if (in_array($user_role, self::CHARGES_HIDDEN_ROLES, true)) {
            return redirect()->route('dashboard');
        }

        // LF-1380 (revisão) — o Diretor de Operações fica no ramo de baixo com
        // QUALQUER das duas definições de âmbito, como em main: ele próprio +
        // getTeamMembers() (a subárvore inteira). É o âmbito das Apólices em
        // Risco (AtRiskPolicyService::scopeFor), para onde os cartões levam;
        // dar-lhe a empresa com `rede_inteira` fazia o contador contar mais do
        // que a lista que abre. Alargar as Cobranças e a lista ao mesmo tempo é
        // decisão da L&F (registada no PR), não deste separador.
        if (in_array($user_role, self::CHARGES_COMPANY_WIDE_ROLES, true)) {
            $ownerIds = null;
        } else {
            [$scope] = AtRiskPolicyService::scopeFor($user);
            $ownerIds = is_array($scope) ? $scope : null;
        }

        $summary = $atRisk->counts($ownerIds);

        return Inertia::render('Dashboard/Index', [
            'role'       => $user_role,
            'reference'  => 'charges',
            'resultados' => [
                'cards'      => $summary['cards'],
                'last_sync'  => $summary['last_sync'],
                'priorities' => $atRisk->overduePriorities($ownerIds),
                // WHOSE book these figures are, in the tab's own words —
                // LF-1391. This tab is the same component for every role and
                // the scope changes underneath it: a consultant sees only the
                // policies they are the consultant of, while a Diretor de
                // Equipa or um DDJ sees their whole structure's (on dev, 150
                // and 146 apólices against 8 and 10 books). Every ⓘ on the tab
                // claimed the consultant's scope to all of them. The counters
                // were right; the sentence under them was not.
                'scope_label' => $this->chargesScopeLabel($ownerIds),
                // Shortcut to the RVS sync page for whoever finds the data
                // stale. Gated by the same roles as the rvs.sync route —
                // showing it to anyone else would link straight into a 403.
                'can_sync'   => $user->hasAnyRole(AtRiskPolicyService::SEE_ALL_ROLES),
            ],
        ]);
    }

    public function credit()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        $user_role = str_replace(' ', '', $user_role);

        $fundingSector = BusinessSector::where('slug', 'fundings')->first();

        // LF-1380 — Diretor de Operações em `propria_estrutura`: só a estrutura
        // dele. As escrituras por quem as fez (fundings.user_id, a mesma coluna
        // da Produção) e os processos pela atribuição das páginas de crédito
        // (creditProposalsFor: Responsável, ou quem submeteu quando não há).
        // null = toda a empresa, como sempre para os outros papéis.
        $scopeIds = $this->structureScopeIds(Auth::user());
        $fundings = fn () => \App\Models\Funding::query()
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('user_id', $scopeIds));

        // Get funding statistics - count by stage to match processos page
        $totalFundings = $fundings()->count();
        $totalFundingAmount = round($fundings()->sum('deed_amount'), 2);

        // Get funding proposals by stage (matching processos page stages)
        $baseQuery = $scopeIds !== null
            ? $this->creditProposalsFor($scopeIds, $fundingSector->id ?? null)
            : Proposal::where('business_sector_id', $fundingSector->id ?? 0);

        // Count by stage to match processos workflow
        $pendingDeedCount = (clone $baseQuery)->where('stage', 'Escrituras Agendada')->count();
        $pendingValidationCount = (clone $baseQuery)->where('stage', 'Documentos em validação')->count();
        $pendingAcceptanceCount = (clone $baseQuery)->where('stage', 'Crédito Aprovado')->count();
        $deededCount = (clone $baseQuery)->where('stage', 'Escriturado')->count();
        $discontinuedCount = (clone $baseQuery)->where('stage', 'Descontinuado')->count();
        $refusedCount = (clone $baseQuery)->where('stage', 'Cancelado')->count();

        // Get monthly funding amounts for current year
        $currentYear = now()->year;
        $monthlyFundings = $fundings()->whereYear('deed_date', $currentYear)
            ->selectRaw('MONTH(deed_date) as month, SUM(deed_amount) as total')
            ->groupBy(DB::raw('MONTH(deed_date)'))
            ->pluck('total', 'month')
            ->toArray();

        $monthlyFundingsArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $monthlyFundingsArray[] = round($monthlyFundings[$i] ?? 0, 2);
        }

        // Get top users by escrituradas (stage = 'Escriturado') proposals amount
        $topUsersByFunding = User::query()
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('id', $scopeIds))
            ->whereHas('proposals', function($query) use ($fundingSector) {
                $query->where('business_sector_id', $fundingSector->id ?? 0)
                      ->where('stage', 'Escriturado');
            })
            ->with(['proposals' => function($query) use ($fundingSector) {
                $query->where('business_sector_id', $fundingSector->id ?? 0)
                      ->where('stage', 'Escriturado');
            }])
            ->get()
            ->map(function($user) use ($fundingSector) {
                // Get fundings related to escrituradas proposals (stage = 'Escriturado')
                $deededProposals = $user->proposals()
                    ->where('business_sector_id', $fundingSector->id ?? 0)
                    ->where('stage', 'Escriturado')
                    ->get();

                $totalFunding = 0;
                foreach ($deededProposals as $proposal) {
                    $funding = \App\Models\Funding::where('proposal_id', $proposal->id)->first();
                    if ($funding) {
                        $totalFunding += $funding->deed_amount;
                    }
                }

                $avatarPath = $user->photo ? "/storage/{$user->photo}" : null;

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'value' => round($totalFunding, 2),
                    'avatar' => $avatarPath,
                    'count' => $deededProposals->count()
                ];
            })
            ->filter(function($user) {
                return $user['value'] > 0; // Only include users with escrituradas proposals
            })
            ->sortByDesc('value')
            ->take(10)
            ->values()
            ->toArray();

        $resultados = [
            'fundings' => [
                'total' => $totalFundings,
                'total_amount' => $totalFundingAmount
            ],
            'proposals' => [
                'deeded' => $deededCount,
                'pending_deed' => $pendingDeedCount,
                'pending_validation' => $pendingValidationCount,
                'pending_acceptance' => $pendingAcceptanceCount,
                'discontinued' => $discontinuedCount,
                'refused' => $refusedCount
            ],
            'stages' => [
                'deeded' => 'Escriturado',
                'pending_deed' => 'Escrituras Agendada',
                'pending_validation' => 'Documentos em validação',
                'pending_acceptance' => 'Crédito Aprovado',
                'discontinued' => 'Descontinuado',
                'refused' => 'Cancelado',
            ],
            'monthly_fundings' => [
                'data' => $monthlyFundingsArray,
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'top_users' => $topUsersByFunding,
            // LF-100124 — o cartão "Total Financiamentos" deste painel navega
            // para /painel/producao (CreditPanel.jsx), e as duas audiências não
            // se cruzam fora do CEO/SuperAdmin: um CreditManager abre o painel
            // de crédito e o cartão levava-o a um 403. O cartão só é clicável
            // quando o destino aceita quem está a ver.
            'can_open_production' => Auth::user()->hasAnyRole(DashboardAccess::ROUTE_ROLES['dashboard.production']),
            // LF-1380 — de quem são estes números (null = toda a empresa).
            'scope' => $this->structureScopeWording($scopeIds),
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'credit',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function production()
    {
        $viewer = Auth::user();
        $user_role = $viewer->getRoleNames()->first();
        $user_role = str_replace(' ', '', $user_role);
        // LF-1374 (auditoria) — the same four roles as everywhere else. This
        // one said `=== 'Coordinator'`, so a Coordenador Nacional typing
        // /painel/producao got colleagues' full names and emails where a
        // regional coordinator gets a first name and no email. The page has no
        // tab on either dashboard; the URL is reachable all the same.
        //
        // LF-100341: a mesma lista de ProductionScope, que também tira da
        // página a produção pessoal do CEO para estes papéis.
        $isCoordinator = ProductionScope::appliesTo($viewer);
        // Só as queries de produção deste ecrã passam por aqui: a rede toda
        // para o coordenador, menos a produção pessoal do CEO.
        $scoped = fn ($query, string $ownerColumn = 'user_id') => ProductionScope::forViewer($viewer, $query, $ownerColumn);

        // Get user_id from request (for linking from wallets page)
        // LF-100403 — a coordenação vê a produção anonimizada: filtrar pelo id
        // real que o /equipa lhe mostra dava a produção daquela pessoa. Para
        // esses papéis o parâmetro é ignorado (fica a produção da empresa).
        $selectedUserId = $isCoordinator ? null : request()->get('user_id');

        // Get production data for all users (similar to team but for financial director)
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();

        // Get date range filters from request for production charts
        $productionYearlyYear = request()->get('production_yearly_year', now()->year);
        $productionMonthlyMonth = request()->get('production_monthly_month', now()->month);
        $productionMonthlyYear = request()->get('production_monthly_year', now()->year);

        // LF-1380 — Diretor de Operações em `propria_estrutura`: a produção da
        // estrutura dele, e um ?user_id de fora dela cai em «toda a
        // estrutura» (como o ?team_member dos separadores de equipa), para o
        // parâmetro não servir para ler a produção de outra pessoa. null = toda
        // a empresa, como sempre para os outros papéis.
        $scopeIds = $this->structureScopeIds(Auth::user());

        if ($scopeIds !== null && $selectedUserId && ! in_array((int) $selectedUserId, $scopeIds, true)) {
            $selectedUserId = null;
        }

        $user = null;
        if ($selectedUserId) {
            $user = User::find($selectedUserId);
        }

        // LF-100341: um coordenador que peça a produção do CEO pelo URL cai no
        // «Todos» (a rede sem o CEO), como um id fora da equipa no separador Equipa.
        if ($user && ! ProductionScope::viewerMaySee($viewer, $user->id)) {
            $user = null;
            $selectedUserId = null;
        }

        // LF-1380 — Diretor de Operações em «própria estrutura»: inerte para os
        // outros papéis ($scopeIds === null). Aplicado sobre o $scoped() acima.
        $inScope = fn ($q) => $q->when($scopeIds !== null, fn ($w) => $w->whereIn('user_id', $scopeIds));

        // Build base query for insurance policies
        $insuranceQuery = $scoped(Policy::where('policy_status_id', $activeStatus->id ?? 0)
            ->whereNull('cancel_date')
            ->whereYear('start_date', $productionYearlyYear)
            ->tap($inScope));

        // If user_id is provided, filter for that user
        if ($user) {
            $insuranceQuery->where('user_id', $user->id);
        }

        // Insurance: Yearly production (monthly totals for selected year)
        $yearlyProductionInsurance = $insuranceQuery
            ->selectRaw('MONTH(start_date) as month, SUM(base_api + complementary_api) as total_api')
            ->groupBy(DB::raw('MONTH(start_date)'))
            ->pluck('total_api', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $yearlyProductionInsuranceArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $yearlyProductionInsuranceArray[] = round($yearlyProductionInsurance[$i] ?? 0, 2);
        }

        // Insurance: Get production data for charts - monthly (by day for selected month)
        $daysInSelectedMonth = Carbon::create($productionMonthlyYear, $productionMonthlyMonth, 1)->daysInMonth;
        $monthlyProductionInsurance = [];

        // Build query for monthly insurance
        $monthlyInsuranceQuery = $scoped(Policy::where('policy_status_id', $activeStatus->id ?? 0)
            ->whereNull('cancel_date')
            ->whereYear('start_date', $productionMonthlyYear)
            ->whereMonth('start_date', $productionMonthlyMonth)
            ->tap($inScope));

        if ($user) {
            $monthlyInsuranceQuery->where('user_id', $user->id);
        }

        // Get policies by day for selected month
        $dailyProductionInsurance = $monthlyInsuranceQuery
            ->selectRaw('DAY(start_date) as day, SUM(base_api + complementary_api) as total_api')
            ->groupBy(DB::raw('DAY(start_date)'))
            ->pluck('total_api', 'day')
            ->toArray();

        // Fill array with 0 for missing days (up to days in selected month)
        for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
            $monthlyProductionInsurance[] = round($dailyProductionInsurance[$i] ?? 0, 2);
        }

        // Funding: Yearly production (monthly totals for selected year)
        $fundingQuery = $scoped(DB::table('fundings')
            ->whereYear('deed_date', $productionYearlyYear)
            ->tap($inScope));

        if ($user) {
            $fundingQuery->where('user_id', $user->id);
        }

        $yearlyProductionFunding = $fundingQuery
            ->selectRaw('MONTH(deed_date) as month, SUM(deed_amount) as total_amount')
            ->groupBy(DB::raw('MONTH(deed_date)'))
            ->pluck('total_amount', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $yearlyProductionFundingArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $yearlyProductionFundingArray[] = round($yearlyProductionFunding[$i] ?? 0, 2);
        }

        // Funding: Get production data for charts - monthly (by day for selected month)
        $monthlyProductionFunding = [];

        // Build query for monthly funding
        $monthlyFundingQuery = $scoped(DB::table('fundings')
            ->whereYear('deed_date', $productionMonthlyYear)
            ->whereMonth('deed_date', $productionMonthlyMonth)
            ->tap($inScope));

        if ($user) {
            $monthlyFundingQuery->where('user_id', $user->id);
        }

        // Get fundings by day for selected month
        $dailyProductionFunding = $monthlyFundingQuery
            ->selectRaw('DAY(deed_date) as day, SUM(deed_amount) as total_amount')
            ->groupBy(DB::raw('DAY(deed_date)'))
            ->pluck('total_amount', 'day')
            ->toArray();

        // Fill array with 0 for missing days (up to days in selected month)
        for ($i = 1; $i <= $daysInSelectedMonth; $i++) {
            $monthlyProductionFunding[] = round($dailyProductionFunding[$i] ?? 0, 2);
        }

        // Só a audiência nomeada chega aqui com $user (ver $selectedUserId).
        $selectedUserData = null;
        if ($user) {
            $selectedUserData = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->photo
            ];
        }

        $resultados = [
            'production' => [
                'insurance' => [
                    'yearly' => $yearlyProductionInsuranceArray,
                    'monthly' => $monthlyProductionInsurance
                ],
                'funding' => [
                    'yearly' => $yearlyProductionFundingArray,
                    'monthly' => $monthlyProductionFunding
                ],
                // Keep backward compatibility
                'yearly' => $yearlyProductionInsuranceArray,
                'monthly' => $monthlyProductionInsurance
            ],
            'selected_user_id' => $selectedUserId ? (int)$selectedUserId : null,
            'selected_user' => $selectedUserData,
            'is_anonymized' => $isCoordinator, // Flag to indicate data is anonymized
            // LF-1380 — de quem são estes números (null = toda a empresa).
            'scope' => $this->structureScopeWording($scopeIds),
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'production',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    /**
     * LF-100408 — de quem é que este utilizador vê a carteira em /painel/carteiras.
     *
     * A audiência nomeada (CEO, SuperAdmin, Direção Financeira) vê toda a gente:
     * null. O Coordenador Nacional vê a rede de produção da empresa inteira — os
     * mesmos papéis dos seus separadores C's/DE's/DDJ's (NETWORK_MARKER_ROLES,
     * readsWholeNetwork) — e ele próprio; não o CEO, outro coordenador ou a
     * direção, que não são rede. Qualquer outro papel que chegue à rota
     * (Coordenador, Coordenador Norte/Sul) vê só a própria subárvore por
     * supervisor_id, com o limite de profundidade e a guarda contra ciclos de
     * subtreeByRoot().
     *
     * @return list<int>|null
     */
    private function walletScopeIds(User $viewer): ?array
    {
        if ($viewer->hasAnyRole(DashboardAccess::NAMED_WALLET_ROLES)) {
            return null;
        }

        // LF-100341: readsWholeNetwork() passou a cobrir os quatro coordenadores
        // (separadores C's/DE's/DDJ's), mas a decisão do LF-100408 para as
        // Carteiras mantém-se: só o Coordenador Nacional lê a rede inteira.
        if (str_replace(' ', '', $viewer->getRoleNames()->first() ?? '') === 'NationalCoordinator') {
            return User::role(self::NETWORK_MARKER_ROLES)->pluck('id')
                ->push($viewer->id)->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        // memberIds() e não subtreeByRoot([$viewer->id]): este reduz o ramo do
        // próprio observador a [ele] (LF-100342, #422) — ver subtreeMembers().
        return array_map('intval', $this->structure()->memberIds($viewer->id));
    }

    public function wallets()
    {
        $viewer = Auth::user();
        $user_role = $viewer->getRoleNames()->first();
        $user_role = str_replace(' ', '', $user_role);
        // LF-100408 (decisão do André, 29/09) — a coordenação vê as carteiras
        // COM nomes, como a audiência nomeada, mas só da sua rede: substitui a
        // anonimização do LF-100196/LF-100403. null = sem restrição.
        $scopeIds = $this->walletScopeIds(Auth::user());
        // LF-100341 (reunião de 25/09): por cima do âmbito de rede, a produção
        // pessoal do CEO fica fora das somas e listas dos coordenadores
        // (ProductionScope, a regra única). As duas regras compõem-se.
        $inScope = fn ($query, string $column = 'user_id') => ProductionScope::forViewer(
            $viewer,
            $query->when($scopeIds !== null, fn ($q) => $q->whereIn($column, $scopeIds)),
            $column
        );

        // Get user_id from request (for linking from policies page)
        // LF-100408 — fora da rede do utilizador, o id não seleciona ninguém.
        $selectedUserId = request()->get('user_id');
        if (($scopeIds !== null && ! in_array((int) $selectedUserId, $scopeIds, true))
            || ($selectedUserId && ! ProductionScope::viewerMaySee($viewer, (int) $selectedUserId))) {
            $selectedUserId = null;
        }

        // Get active status for policies
        $activeStatus = PolicyStatus::where('slug', 'active')->first();

        // Get global wallet value - all active non-cancelled policies
        $globalWalletValue = $inScope(Policy::where('policy_status_id', $activeStatus->id ?? 0))
            ->whereNull('cancel_date')
            ->get()
            ->sum(fn($policy) => $policy->getValorCarteira());

        // Total portfolio value (same as wallet — all active policies)
        $globalPortfolioValue = $inScope(Policy::where('policy_status_id', $activeStatus->id ?? 0))
            ->whereNull('cancel_date')
            ->sum(DB::raw('COALESCE(base_api, 0) + COALESCE(complementary_api, 0)'));

        // "Em dia" value - only policies with all payments current
        $globalPaidValue = $inScope(Policy::where('policy_status_id', $activeStatus->id ?? 0))
            ->whereNull('cancel_date')
            ->where('current_payment_status', 'all_paid')
            ->sum(DB::raw('COALESCE(base_api, 0) + COALESCE(complementary_api, 0)'));

        // Get wallet value per user with unlock information
        $walletByUser = $inScope(Policy::where('policy_status_id', $activeStatus->id ?? 0))
            ->whereNull('cancel_date')
            ->with('user.roles')
            ->get()
            ->groupBy('user_id')
            ->map(function($policies, $userId) {
                // LF-100407 — $user é null quando a apólice não tem dono: user_id
                // nulo (a FK é ON DELETE SET NULL) ou um id que já não existe.
                // A linha fica («N/A»), para os totais continuarem a bater certo;
                // antes, ler-lhe as propriedades dava 500 à página inteira.
                $user = $policies->first()->user;
                $walletValue = $policies->sum(fn($policy) => $policy->getValorCarteira());
                $policyCount = $policies->count();

                // Get wallet unlock information
                $walletUnlocked = $user?->wallet_unlocked ?? false;
                $unlockStartDate = $user?->unlock_start_date ? Carbon::parse($user->unlock_start_date)->format('Y-m-d') : null;

                // Calculate current API from the policies in wallet (all_paid policies)
                // API is base_api + complementary_api from the same policies that are in the wallet
                $currentAPI = $policies->sum(fn($policy) => $policy->totalApi());

                // Get required API based on user role
                $userRole = $user?->roles->first()?->name ?? '';
                $walletSupported = \App\Services\WalletUnlock\WalletUnlockVerifier::supportsRole($userRole);
                // Same as the personal bar: honour a per-user threshold override.
                $requiredAPI = $walletSupported ? CommissionSetting::getWalletUnlockThreshold($userRole, null, $user) : 0;

                $registerDate = $user?->register_date ? Carbon::parse($user->register_date)->format('Y-m-d') : null;

                return [
                    'id' => $userId,
                    'name' => $user->name ?? 'N/A',
                    'email' => $user->email ?? null,
                    'wallet_value' => round($walletValue, 2),
                    'policy_count' => $policyCount,
                    'avatar' => $user->photo ?? null,
                    'wallet_unlocked' => $walletUnlocked,
                    'wallet_supported' => $walletSupported,
                    'register_date' => $registerDate,
                    'unlock_start_date' => $unlockStartDate,
                    'current_api' => round($currentAPI, 2),
                    'required_api' => $requiredAPI,
                    'api_percentage' => $requiredAPI > 0 ? round(($currentAPI / $requiredAPI) * 100, 1) : 0
                ];
            })
            ->sortByDesc('wallet_value')
            ->values()
            ->toArray();

        // Get expected wallet payments - commission policies with type WP (Personal Wallet) or WT (Team Wallet)
        $currentYear = now()->year;
        $currentMonth = now()->month;

        $paidCommissionStatus = CommissionStatus::where('slug', 'paid')->first();
        $pendingCommissionStatus = CommissionStatus::where('slug', 'pending-payment')->first();
        $pendingReceiptStatus = CommissionStatus::where('slug', 'pending-receipt')->first();

        // Get total expected wallet payments (all time)
        $totalExpectedWalletPayments = $inScope(CommissionPolicy::whereIn('type', ['WP', 'WT']))
            ->sum('total_commission');

        // Get wallet payments by user
        $walletPaymentsByUser = $inScope(CommissionPolicy::whereIn('type', ['WP', 'WT']))
            ->with(['user', 'commission'])
            ->get()
            ->groupBy('user_id')
            ->map(function($policies, $userId) {
                $user = $policies->first()->user;
                $totalExpected = $policies->sum('total_commission');

                // Get current month expected payments
                $currentMonthExpected = $policies->filter(function($policy) {
                    $commission = $policy->commission;
                    return $commission &&
                           $commission->year == now()->year &&
                           $commission->month == now()->month;
                })->sum('total_commission');

                return [
                    'id' => $userId,
                    'name' => $user->name ?? 'N/A',
                    'email' => $user->email ?? null,
                    'total_expected' => round($totalExpected, 2),
                    'current_month_expected' => round($currentMonthExpected, 2),
                    'avatar' => $user->photo ?? null
                ];
            })
            ->sortByDesc('total_expected')
            ->values()
            ->toArray();

        // Get wallet payments by month for current year
        $walletPaymentsByMonth = $inScope(CommissionPolicy::whereIn('type', ['WP', 'WT']), 'commission_policies.user_id')
            ->whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            // Mês = commissions.month, nunca MONTH(created_at) (ver contracts()).
            ->selectRaw('commissions.month as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('commissions.month')
            ->pluck('total', 'month')
            ->toArray();

        // Fill array with 0 for missing months
        $walletPaymentsArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $walletPaymentsArray[] = round($walletPaymentsByMonth[$i] ?? 0, 2);
        }

        // Get selected user data (LF-100408: só um id dentro da rede chega aqui)
        $selectedUserData = null;
        if ($selectedUserId) {
            $selectedUser = User::find($selectedUserId);
            if ($selectedUser) {
                $selectedUserData = [
                    'id' => $selectedUser->id,
                    'name' => $selectedUser->name,
                    'email' => $selectedUser->email,
                    'avatar' => $selectedUser->photo
                ];
            }
        }

        // Cancelled wallet policies per user — so consultants/TDs can see which of their
        // carteira policies were cancelled. Scoped to the current calendar year.
        $currentYear = Carbon::now()->year;
        $cancelledWalletByUser = $inScope(Policy::whereNotNull('cancel_date'))
            ->whereYear('cancel_date', $currentYear)
            ->whereNotNull('user_id')
            ->with('insuranceType:id,slug,name')
            ->get()
            ->groupBy('user_id')
            ->mapWithKeys(function ($policies, $userId) {
                return [$userId => [
                    'count' => $policies->count(),
                    'total_wallet_value' => round($policies->sum(fn($p) => $p->getValorCarteira()), 2),
                    'policies' => $policies->map(fn($p) => [
                        'number' => $p->number,
                        'cancel_date' => $p->cancel_date,
                        'start_date' => $p->start_date,
                        'wallet_value' => round($p->getValorCarteira(), 2),
                        'insurance_type' => $p->insuranceType?->slug ?? $p->insurance_type,
                    ])->values(),
                ]];
            });

        $resultados = [
            'global' => [
                'wallet_value' => round($globalWalletValue, 2),
                'portfolio_value' => round($globalPortfolioValue, 2),
                'paid_value' => round($globalPaidValue, 2),
                'total_expected_payments' => round($totalExpectedWalletPayments, 2)
            ],
            'by_user' => [
                'wallet_values' => $walletByUser,
                'expected_payments' => $walletPaymentsByUser,
                'cancelled_wallet' => $cancelledWalletByUser,
            ],
            'chart' => [
                'data' => $walletPaymentsArray,
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
            ],
            'selected_user_id' => $selectedUserId ? (int)$selectedUserId : null,
            'selected_user' => $selectedUserData,
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'wallets',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    /**
     * Roles that may open the Financeira's monthly close (LF-1376).
     *
     * The same two the underlying screens are gated to — /financeira/escriturados,
     * /comissoes/gerar, /comissoes/financeira, /pagamentos/interno and
     * /comissoes/divida-cancelados are all `role:CEO|FinancialDirector`. A tab
     * that showed a number nobody could click through to would be a dead end.
     *
     * Public because routes/web.php builds the `role:` middleware from it: uma
     * lista, não duas que podem divergir. Os dois painéis desenham mesmo o
     * separador (CEODashboard.jsx e FinancialDirectorDashboard.jsx) — um papel
     * que passe a rota sem ramo para desenhar apanha um ecrã em branco.
     *
     * ATENÇÃO a quem acrescentar aqui um papel: a rota abre-se no mesmo
     * instante, mas as barras de separadores são JSX escrito à mão. Sem juntar
     * o NavButton E o ramo `reference === 'close'` ao painel desse papel, ele
     * passa a rota e aterra num ecrã em branco — e não há teste que apanhe
     * isso, porque o lado PHP responde 200. Acrescenta-se o papel e o ramo na
     * mesma alteração, sempre.
     *
     * (Na direção contrária a lista é segura: esvaziá-la dá `role:` com [''],
     * e nenhum papel se chama '' — falha fechada.)
     */
    public const FINANCIAL_CLOSE_ROLES = ['CEO', 'FinancialDirector'];

    /**
     * Tabs the Financeira's dashboard retires while the experimental proposal
     * is on (LF-1376): Contratos, Total, Despesas and Pagamentos.
     *
     * They stay reachable for the CEO, whose dashboard keeps them — only the
     * Financeira is redirected, so that typing an old URL (or a bookmark) with
     * the flag on lands on the tab that replaced them instead of on a page
     * whose tab bar no longer offers it.
     */
    private const FINANCIAL_RETIRED_TABS = ['contracts', 'total', 'expenses', 'payments'];

    /**
     * True when this viewer is the Financeira AND the proposal is on, i.e. when
     * the four retired tabs are not part of her dashboard any more.
     */
    private function financialTabsReorganised(string $userRole): bool
    {
        return $userRole === 'FinancialDirector' && Features::experimental();
    }

    /**
     * True when THIS tab is one of the four the Financeira's dashboard retires.
     *
     * Takes the reference so the constant above is the single list — a tab
     * added to it starts redirecting without touching five call sites, and a
     * method that redirects without being on the list is a contradiction the
     * reader can see.
     */
    private function financialTabRetired(string $userRole, string $reference): bool
    {
        return $this->financialTabsReorganised($userRole)
            && in_array($reference, self::FINANCIAL_RETIRED_TABS, true);
    }

    /**
     * The month the close tab opens on: `?ano=&mes=`, else the most recent month
     * that actually has a commission run, else the current month.
     *
     * Defaulting to "now" is what makes the screen unreadable today — the run
     * for a month happens in the month AFTER it (on dev every commission row of
     * month M was created in M+1), so on any day before the close the current
     * month is legitimately all zeros and the dashboard looks broken rather than
     * empty. The last closed month is the one the Financeira is actually
     * working on.
     */
    private function closeMonth(): array
    {
        $latest = Commission::query()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first(['year', 'month']);

        $year = (int) request()->integer('ano', (int) ($latest->year ?? now()->year));
        $month = (int) request()->integer('mes', (int) ($latest->month ?? now()->month));

        if ($month < 1 || $month > 12) {
            $month = (int) ($latest->month ?? now()->month);
        }
        if ($year < 2000 || $year > (int) now()->year + 1) {
            $year = (int) ($latest->year ?? now()->year);
        }

        return [$year, $month];
    }

    /**
     * The Fecho do mês tab (LF-1376) — PROPOSAL, behind Features::experimental().
     *
     * One screen for the work the role actually does, in the order it is done:
     * mark the deeds (/financeira/escriturados), generate the commissions
     * (/comissoes/gerar), collect the receipts and pay them
     * (/comissoes/financeira), pay the internal salaries (/pagamentos/interno)
     * and watch the cancellation debt (/comissoes/divida-cancelados).
     *
     * Every figure is company-wide — the Financeira closes for the whole
     * company, there is no book to scope to — and every one of them is a count
     * or a sum, never a name.
     */
    public function close()
    {
        abort_unless(Features::experimental(), 404);

        $user = Auth::user();
        $user_role = str_replace(' ', '', $user->getRoleNames()->first());

        [$year, $month] = $this->closeMonth();

        // ---- Antes de gerar -------------------------------------------------
        // The queue /financeira/escriturados offers, by the same definition it
        // uses: deeded credit processes with no Funding row yet. It is a queue,
        // not a period — an unmarked deed from June is still unmarked today —
        // so no date filter. Generating the commissions before this is empty
        // leaves that production out of the run (LF-1400).
        $fundingSectorId = BusinessSector::where('slug', 'fundings')->value('id');
        $awaitingRegistration = Proposal::where('business_sector_id', $fundingSectorId ?? 0)
            ->whereIn('stage', self::FUNDING_STAGES_DEEDED)
            ->whereNotIn('id', Funding::whereNotNull('proposal_id')->select('proposal_id'))
            ->count();

        // ---- O fecho do mês escolhido ---------------------------------------
        // commissions.year/month is the month being PAID FOR, which is the month
        // the Financeira names. created_at is when the run was executed (always
        // the following month) and is never used as the period here.
        $monthly = fn () => Commission::where('year', $year)->where('month', $month);

        $generated = $monthly()->count();
        $withoutReceipt = $monthly()->doesntHave('receipt')->count();

        $paidStatusId = CommissionStatus::where('slug', 'paid')->value('id');
        if ($paidStatusId === null) {
            // No "paid" status configured: nothing can be paid, so everything
            // generated is still owed. Never split on a null id — `!= null`
            // matches no row in SQL and would report zero of both.
            $paidCount = 0;
            $unpaidCount = $generated;
            $unpaidAmount = (float) $monthly()->sum('net_amount');
        } else {
            $paidCount = $monthly()->where('commission_status_id', $paidStatusId)->count();
            $unpaidQuery = fn () => $monthly()->where(function ($q) use ($paidStatusId) {
                $q->where('commission_status_id', '!=', $paidStatusId)
                    ->orWhereNull('commission_status_id');
            });
            $unpaidCount = $unpaidQuery()->count();
            $unpaidAmount = (float) $unpaidQuery()->sum('net_amount');
        }

        // Same "Total Líquido" the Financeira list and the receipt PDF show:
        // the stored net plus the manual acertos (ComissoesController::financial).
        $netAmount = (float) $monthly()->sum('net_amount')
            + (float) \App\Models\CommissionAdjustment::whereIn(
                'commission_id',
                $monthly()->select('id')
            )->sum('amount');

        // ---- A produção de crédito que entra no fecho -----------------------
        // Deeds registered IN the month, by deed_date — the date the Financeira
        // types on /financeira/escriturados, and the one the production chart
        // and the consultant's "Efetuadas" counter use.
        $deeds = Funding::whereYear('deed_date', $year)->whereMonth('deed_date', $month);
        $deedCount = (clone $deeds)->count();
        $deedAmount = (float) (clone $deeds)->sum('deed_amount');

        // ---- Pagamentos internos e dívida -----------------------------------
        $salaries = SalaryPayment::where('year', $year)->where('month', $month);
        $salaryCount = (clone $salaries)->count();
        $salaryAmount = (float) (clone $salaries)->sum('amount');

        // Cancellation debt is a running ledger: the balance of a person is the
        // balance_after of their LAST entry (CancellationDebtBalance::latestBalanceFor),
        // not the sum of the entries. Only positive balances are debt; the
        // ledger clamps at zero exactly as that accessor does. No period: a
        // balance is a standing figure.
        $latestEntryIds = CancellationDebtBalance::query()
            ->selectRaw('MAX(id)')
            ->groupBy('user_id');
        $debtRows = CancellationDebtBalance::whereIn('id', $latestEntryIds)
            ->where('balance_after', '>', 0);
        $debtPeople = (clone $debtRows)->count();
        $debtAmount = (float) (clone $debtRows)->sum('balance_after');

        return Inertia::render('Dashboard/Index', [
            'role' => $user_role,
            'reference' => 'close',
            'resultados' => [
                'close' => [
                    'year' => $year,
                    'month' => $month,
                    'queue' => [
                        'awaiting_registration' => $awaitingRegistration,
                        'route' => route('financial.escriturados'),
                        'generate_route' => route('commissions.generate'),
                    ],
                    'commissions' => [
                        'generated' => $generated,
                        'without_receipt' => $withoutReceipt,
                        'unpaid' => $unpaidCount,
                        'paid' => $paidCount,
                        'net_amount' => round($netAmount, 2),
                        'unpaid_amount' => round($unpaidAmount, 2),
                        'route' => route('commissions.financial'),
                    ],
                    'deeds' => [
                        'count' => $deedCount,
                        'amount' => round($deedAmount, 2),
                    ],
                    'salaries' => [
                        'count' => $salaryCount,
                        'amount' => round($salaryAmount, 2),
                        'route' => route('payments.internal'),
                    ],
                    'debt' => [
                        'people' => $debtPeople,
                        'amount' => round($debtAmount, 2),
                    ],
                ],
            ],
        ]);
    }

}
