<?php

namespace App\Http\Controllers;

use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use App\Services\MockModeService;

class ComissoesController extends Controller
{
    /**
     * LF-100338 — quem entra em «Comissões» (financeira). A mesma regra
     * decide se o cartão da página inicial é desenhado (routeAccess.
     * commissionsFinancial): o SuperAdmin via o cartão e levava 403.
     */
    public const FINANCIAL_ROLES = ['FinancialDirector', 'CEO'];

    public static function canOpenFinancial(?\App\Models\User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::FINANCIAL_ROLES);
    }

    public function __invoke()
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        // For Trainee users in mock mode, add a sample commission for previous month
        $monthlySummaries = collect();
        if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
            $previousMonth = now()->subMonth();
            $mockCommissionId = 'mock_commission_' . $previousMonth->year . '_' . $previousMonth->month;
            
            // Check if we already created this mock commission
            $existingMockReceipt = MockModeService::getMockCommissionReceipt($mockCommissionId);
            
            $monthlySummaries = collect([
                [
                    'id' => $mockCommissionId,
                    'month' => $previousMonth->month,
                    'year' => $previousMonth->year,
                    'status' => $existingMockReceipt ? 'pending-payment' : 'pending-receipt',
                    'total_api' => 15000.00,
                    'gross_commission' => 1200.00,
                    'net_amount' => 1080.00,
                    'retention_fund' => 120.00,
                    'bonus_receivable' => 0.00,
                    'bonus_refund' => 0.00,
                    'has_receipt' => $existingMockReceipt !== null,
                    'is_paid' => false,
                    'created_at' => $previousMonth->toDateTimeString(),
                    'is_mock' => true,
                ]
            ]);
        } else {
            // For real users, get from database
            MockModeService::ensureNotMockMode();
        }
        
        // For non-CEO/non-FinancialDirector users, only show commissions from published months
        $isPrivilegedUser = $user->hasAnyRole(['CEO', 'FinancialDirector']);
        $publishedMonths = $isPrivilegedUser ? null : GeneralSetting::getPublishedCommissionMonths();

        $commissionPoliciesQuery = CommissionPolicy::with(['commission.commissionStatus', 'user'])
            ->where('user_id', $user->id);

        if (!$isPrivilegedUser) {
            $commissionPoliciesQuery->whereHas('commission', function ($q) use ($publishedMonths) {
                if (empty($publishedMonths)) {
                    $q->whereRaw('1 = 0');
                    return;
                }
                $q->where(function ($qq) use ($publishedMonths) {
                    foreach ($publishedMonths as $pm) {
                        $qq->orWhere(function ($q3) use ($pm) {
                            $q3->where('year', (int) ($pm['year'] ?? 0))
                                ->where('month', (int) ($pm['month'] ?? 0));
                        });
                    }
                });
            });
        }

        $commissionPolicies = $commissionPoliciesQuery
            ->orderBy('created_at', 'desc')
            ->get();

        $transformedData = $commissionPolicies->map(function ($policy) {
            return [
                'id' => $policy->id,
                'commission_id' => $policy->commission_id,
                'status' => $policy->commission->commissionStatus->slug ?? 'pending-receipt',
                'type' => $this->mapTypeToFrontend($policy->type),
                'policy_number' => $policy->policy_number,
                'start_date' => $policy->start_date,
                'cancel_date' => $policy->cancel_date,
                'nif' => $policy->nif,
                'insurance_type' => $policy->insurance_type,
                'payment_splitting' => $policy->payment_splitting,
                'total_api' => (float) $policy->total_api,
                'total_commission' => (float) $policy->total_commission,
                'charged_base_ammount' => (float) $policy->charged_base_ammount,
                'base_api' => (float) $policy->base_api,
                'base_rate' => (float) $policy->base_rate,
                'base_commission' => (float) $policy->base_commission,
                'charged_complementary_ammount' => (float) $policy->charged_complementary_ammount,
                'complementary_api' => (float) $policy->complementary_api,
                'complementary_rate' => (float) $policy->complementary_rate,
                'complementary_commission' => (float) $policy->complementary_commission,
                'months_paid' => $policy->months_paid,
                'user_id' => $policy->user_id,
                'created_at' => $policy->created_at,
                'updated_at' => $policy->updated_at,
            ];
        });

        $pendingReceipt = $transformedData->where('status', 'pending-receipt')->values();
        $pendingPayment = $transformedData->where('status', 'pending-payment')->values();
        $paid = $transformedData->where('status', 'paid')->values();

        // Get monthly commission summaries (only for real users, mock already set above)
        if (!$monthlySummaries->isNotEmpty() || ($user_role != 'Trainee' || !MockModeService::isMockModeEnabled())) {
            $monthlySummariesQuery = \App\Models\Commission::with(['commissionStatus', 'commissionInsuranceTotals', 'commissionFundingTotals', 'commissionFundings', 'commissionTeamOverrides', 'policies', 'receipt'])
                ->where('user_id', $user->id);

            if (!$isPrivilegedUser) {
                $monthlySummariesQuery->where(function ($q) use ($publishedMonths) {
                    if (empty($publishedMonths)) {
                        $q->whereRaw('1 = 0');
                        return;
                    }
                    foreach ($publishedMonths as $pm) {
                        $q->orWhere(function ($q3) use ($pm) {
                            $q3->where('year', (int) ($pm['year'] ?? 0))
                                ->where('month', (int) ($pm['month'] ?? 0));
                        });
                    }
                });
            }

            $monthlySummaries = $monthlySummariesQuery
                ->with('adjustments')
                ->orderBy('year', 'desc')
                ->orderBy('month', 'desc')
                ->get()
                ->map(function ($commission) {
                    $personalTotals = $commission->commissionInsuranceTotals->where('type', 'P')->first();
                    $teamTotals = $commission->commissionInsuranceTotals->where('type', 'T')->first();

                    return [
                        'id' => $commission->id,
                        'month' => $commission->month,
                        'year' => $commission->year,
                        'status' => $commission->commissionStatus->slug ?? 'pending-receipt',
                        'total_api' => (float) $commission->total_api,
                        // LF-1599: the stored gross, the one the net comes from.
                        'gross_commission' => $commission->displayedGross(),
                        // Trust stored net_amount + adjustments.
                        'net_amount' => (float) $commission->net_amount + (float) $commission->adjustments->sum('amount'),
                        'retention_fund' => (float) $commission->retention_fund,
                        'commission_refund_total' => (float) $commission->commission_refund_total,
                        'bonus_receivable' => (float) ($personalTotals->bonus_receivable ?? 0) + (float) ($teamTotals->bonus_receivable ?? 0),
                        'bonus_refund' => (float) ($personalTotals->bonus_refund ?? 0) + (float) ($teamTotals->bonus_refund ?? 0),
                        'has_receipt' => $commission->hasReceipt(),
                        'is_paid' => $commission->isPaid(),
                        'created_at' => $commission->created_at,
                    ];
                });
        }

        $debtBalance = \App\Models\CancellationDebtBalance::latestBalanceFor($user->id);
        $retentionFundTotal = \App\Support\RetentionFund::forUser($user);

        // Optional deep link used by Mida; keep the existing visibility/publication scope.
        //
        // Isto é um GET de página, não um formulário: um filtro incompleto ou
        // fora de gama (um URL editado à mão, um link antigo) NÃO pode rebentar
        // com um redirect-back cheio de erros — mostra-se a página inteira, que
        // é o que o utilizador pediu. A Mida manda sempre os dois valores.
        $period = null;
        $requested = request()->only(['month', 'year']);
        if (isset($requested['month'], $requested['year'])
            && !\Illuminate\Support\Facades\Validator::make($requested, [
                'month' => 'required|integer|between:1,12',
                'year' => 'required|integer|between:2000,2100',
            ])->fails()) {
            $period = ['month' => (int) $requested['month'], 'year' => (int) $requested['year']];
            $monthlySummaries = $monthlySummaries->filter(fn ($summary) =>
                (int) $summary['month'] === (int) $period['month'] &&
                (int) $summary['year'] === (int) $period['year']
            )->values();
        }

        return Inertia::render('Comissoes/Consultor', [
            'unpublishedNotice' => $period === null ? $this->unpublishedNotice($isPrivilegedUser, $publishedMonths) : null,
            'period' => $period,
            'commissionPolicies' => $transformedData,
            'pendingReceipt' => $pendingReceipt,
            'pendingPayment' => $pendingPayment,
            'paid' => $paid,
            'monthlySummaries' => $monthlySummaries,
            'debtBalance' => round((float) $debtBalance, 2),
            'retentionFundTotal' => round((float) $retentionFundTotal, 2),
            // LF-1492 — a ligação ao painel de comissões, a quem a rota deixa entrar.
            'canOpenCommissionsDashboard' => CommissionsDashboardController::canOpen($user),
            // LF-1651 — a ligação a «Comissões a guardar», a quem a rota deixa entrar.
            'canOpenCommissionSavings' => CommissionSavingsController::canOpen($user),
        ]);
    }

    private const MONTHS_PT = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril', 5 => 'maio', 6 => 'junho',
        7 => 'julho', 8 => 'agosto', 9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];

    /**
     * LF-1472 — quem não é CEO/Direção Financeira só vê meses publicados; com o
     * mês anterior ainda por publicar (e nenhum extrato visível) a página ficava
     * vazia, sem explicação. Devolve a frase a mostrar, ou null. Só diz o nome
     * do mês: não revela se existe extrato nem valores por publicar.
     */
    private function unpublishedNotice(bool $isPrivilegedUser, ?array $publishedMonths): ?string
    {
        if ($isPrivilegedUser) {
            return null;
        }

        $previous = now()->subMonthNoOverflow();
        foreach ($publishedMonths ?? [] as $pm) {
            if ((int) ($pm['year'] ?? 0) === $previous->year && (int) ($pm['month'] ?? 0) === $previous->month) {
                return null;
            }
        }

        return 'Se tiver comissões em '.self::MONTHS_PT[$previous->month].', o extrato fica disponível quando a gestão o publicar.';
    }

    public function last()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'list'
        ];

        return Inertia::render('Comissoes/Last', $props);
    }

    public function financial()
    {
        $user = Auth::user();
        
        // Financial role and CEO can access
        if (! self::canOpenFinancial($user)) {
            abort(403, 'Apenas a Direção Financeira e o CEO têm acesso a esta página.');
        }

        // Get filters from request
        $userId = request()->get('user_id');
        $startDate = request()->get('start_date');
        $endDate = request()->get('end_date');
        $receiptStatus = request()->get('receipt_status'); // 'with_receipt', 'without_receipt', null
        $paymentStatus = request()->get('payment_status'); // 'paid', 'unpaid', null
        $search = request()->get('search'); // free-text: user name/email/agent_code or month/year
        $sort = request()->get('sort', 'date_desc'); // date_desc | name_asc | name_desc | number_asc | number_desc

        // Build query. Only load the relations actually used below — no receipt.document
        // (only receipt->file_name is read) and a slim user select.
        $query = Commission::with([
            'user:id,name,email,agent_code',
            'commissionStatus',
            'receipt',
            'commissionInsuranceTotals',
            'commissionFundingTotals',
            'commissionFundings',
            'commissionTeamOverrides',
            'policies',
            'adjustments'
        ]);

        // Filter by user
        if ($userId) {
            $query->where('user_id', $userId);
        }

        // Free-text search (moved server-side so it works across the whole dataset,
        // not just the current page).
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($uq) use ($search) {
                    $uq->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('email', 'LIKE', "%{$search}%")
                        ->orWhere('agent_code', 'LIKE', "%{$search}%");
                })->orWhereRaw("CONCAT(month, '/', year) LIKE ?", ["%{$search}%"]);
            });
        }

        // Filter by date range
        if ($startDate || $endDate) {
            $query->where(function ($q) use ($startDate, $endDate) {
                if ($startDate) {
                    $q->whereRaw("STR_TO_DATE(CONCAT(year, '-', month, '-01'), '%Y-%m-%d') >= ?", [$startDate]);
                }
                if ($endDate) {
                    $q->whereRaw("STR_TO_DATE(CONCAT(year, '-', month, '-01'), '%Y-%m-%d') <= ?", [$endDate]);
                }
            });
        }

        // Filter by receipt status
        if ($receiptStatus === 'with_receipt') {
            $query->has('receipt');
        } elseif ($receiptStatus === 'without_receipt') {
            $query->doesntHave('receipt');
        }

        // Look up the "paid" status id once — reused by the payment filter below
        // and the row mapping further down (avoids re-querying it per row).
        $paidStatusId = CommissionStatus::where('slug', 'paid')->value('id');

        // Filter by payment status. "Pagas" = paid; "Não Pagas" = anything not yet
        // paid (both pending-receipt and pending-payment), matching the label.
        if ($paymentStatus === 'paid' && $paidStatusId !== null) {
            $query->where('commission_status_id', $paidStatusId);
        } elseif ($paymentStatus === 'unpaid' && $paidStatusId !== null) {
            $query->where(function ($q) use ($paidStatusId) {
                $q->where('commission_status_id', '!=', $paidStatusId)
                    ->orWhereNull('commission_status_id');
            });
        }

        // Apply sort at the DB level so pagination sorts the whole result set,
        // not just the rows on the current page. Name / agent-code sorts use a
        // correlated sub-query on users to avoid a join clobbering commissions.*.
        $userColumn = fn ($col) => \App\Models\User::select($col)
            ->whereColumn('users.id', 'commissions.user_id');
        switch ($sort) {
            case 'name_asc':
                $query->orderBy($userColumn('name'), 'asc');
                break;
            case 'name_desc':
                $query->orderBy($userColumn('name'), 'desc');
                break;
            case 'number_asc':
            case 'number_desc':
                // Numeric-aware order on agent_code, with empty/null codes always
                // pushed to the bottom (not floated to the top by MySQL NULL-first).
                $dir = $sort === 'number_asc' ? 'asc' : 'desc';
                $agentSub = '(select agent_code from users where users.id = commissions.user_id)';
                $query->orderByRaw("($agentSub is null or $agentSub = '') asc")
                    ->orderByRaw("cast($agentSub as unsigned) $dir")
                    ->orderByRaw("$agentSub $dir");
                break;
            default: // date_desc
                $query->orderBy('year', 'desc')
                    ->orderBy('month', 'desc')
                    ->orderBy('created_at', 'desc');
                break;
        }

        // Paginate — never load the entire commissions table at once. On a slow
        // host the old ->get() over every row (each firing extra receipt/status
        // queries) is what timed the page out.
        $commissions = $query->paginate(20)
            ->withQueryString()
            ->through(function ($commission) use ($paidStatusId) {
                $personalTotals = $commission->commissionInsuranceTotals->where('type', 'P')->first();
                $teamTotals = $commission->commissionInsuranceTotals->where('type', 'T')->first();

                // LF-1599: the stored gross, the one the net comes from.
                $activeGross = $commission->displayedGross();

                return [
                    'id' => $commission->id,
                    'user_id' => $commission->user_id,
                    // Defensive parity guard, mirroring ceoDebug()'s ?-> usage: never
                    // let a null user fatal the whole listing. Note: commissions.user_id
                    // is an ON DELETE CASCADE FK, so a null user is actually unreachable
                    // unless prod's FK is somehow missing — this is hardening, not a
                    // confirmed repro. LF-272's reported 27/07 500 has a SEPARATE cause
                    // (most likely the pre-14/07 listing timeout — a cPanel gateway 500
                    // with no Laravel exception — since fixed by 313622b40); do NOT treat
                    // this guard as closing LF-272.
                    'user_name' => $commission->user->name ?? '(utilizador removido)',
                    'user_email' => $commission->user->email ?? null,
                    'agent_code' => $commission->user->agent_code ?? null,
                    'month' => $commission->month,
                    'year' => $commission->year,
                    'status' => $commission->commissionStatus->slug ?? 'pending-receipt',
                    'status_name' => $commission->commissionStatus->name ?? 'Pendente de Recibo',
                    'total_api' => (float) $commission->total_api,
                    'gross_commission' => $activeGross,
                    // Match the receipt/PDF "Total Líquido": stored net + manual adjustments (acertos).
                    'net_amount' => (float) $commission->net_amount + (float) $commission->adjustments->sum('amount'),
                    'adjustments_total' => (float) $commission->adjustments->sum('amount'),
                    'retention_fund' => (float) $commission->retention_fund,
                    'bonus_receivable' => (float) ($personalTotals->bonus_receivable ?? 0) + (float) ($teamTotals->bonus_receivable ?? 0),
                    'bonus_refund' => (float) ($personalTotals->bonus_refund ?? 0) + (float) ($teamTotals->bonus_refund ?? 0),
                    // Use the already eager-loaded relations instead of firing a
                    // fresh query per row (the old hasReceipt()/isPaid() N+1).
                    'has_receipt' => $commission->receipt !== null,
                    'is_paid' => $paidStatusId !== null && $commission->commission_status_id === $paidStatusId,
                    'receipt_file_name' => $commission->receipt->file_name ?? null,
                    'created_at' => $commission->created_at,
                ];
            });

        // Get all users for filter dropdown - include all users, not just those with commissions
        // This ensures the selected user appears in the dropdown even if they don't have commissions yet
        $users = \App\Models\User::select('id', 'name', 'email', 'agent_code')
            ->with('roles')
            ->get()
            ->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'agent_code' => $user->agent_code,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                ];
            })
            ->sortBy('name')
            ->values();

        return Inertia::render('Comissoes/Financial', [
            'commissions' => $commissions,
            'users' => $users,
            'filters' => [
                'user_id' => $userId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'receipt_status' => $receiptStatus,
                'payment_status' => $paymentStatus,
                'search' => $search,
                'sort' => $sort,
            ],
            'canOpenCommissionsDashboard' => CommissionsDashboardController::canOpen($user),
            // LF-1651 — a ligação a «Comissões a guardar», a quem a rota deixa entrar.
            'canOpenCommissionSavings' => CommissionSavingsController::canOpen($user),
            // LF-1652 — a ligação aos prémios em atraso, só a quem a rota deixa entrar.
            'canOpenOverduePremiums' => $user->hasAnyRole(['CEO', 'FinancialDirector']),
        ]);
    }

    public function ceoDebug()
    {
        $user = Auth::user();

        // Only CEO and Financial Director roles can access
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Apenas o CEO e a Direção Financeira têm acesso a esta página.');
        }

        // Get filters from request
        $userId = request()->get('user_id');
        $startDate = request()->get('start_date');
        $endDate = request()->get('end_date');

        // Query saved commissions from DB (much faster than recalculating)
        $query = Commission::with(['user:id,name,email', 'user.roles', 'commissionStatus', 'policies', 'commissionFundings', 'commissionFundingTotals', 'commissionInsuranceTotals', 'adjustments']);

        if ($userId) {
            $query->where('user_id', $userId);
        }

        if ($startDate && $endDate) {
            $start = \Carbon\Carbon::parse($startDate);
            $end = \Carbon\Carbon::parse($endDate);
            $query->where(function ($q) use ($start, $end) {
                $current = $start->copy()->startOfMonth();
                while ($current->lte($end->copy()->endOfMonth())) {
                    $q->orWhere(function ($sq) use ($current) {
                        $sq->where('year', $current->year)->where('month', $current->month);
                    });
                    $current->addMonth();
                }
            });
        } elseif ($startDate) {
            $start = \Carbon\Carbon::parse($startDate);
            $query->where('year', $start->year)->where('month', $start->month);
        } elseif ($endDate) {
            $end = \Carbon\Carbon::parse($endDate);
            $query->where('year', $end->year)->where('month', $end->month);
        }

        // Search filter
        $search = request()->get('search', '');
        if ($search) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                  ->orWhere('email', 'LIKE', "%{$search}%");
            });
            // Also match month/year pattern like "1/2026" or "2026"
            if (preg_match('/^(\d{1,2})\/(\d{4})$/', $search, $m)) {
                $query->orWhere(function ($q) use ($m) {
                    $q->where('month', (int)$m[1])->where('year', (int)$m[2]);
                });
            }
        }

        // Aggregated totals — sum stored net_amount + adjustments. See
        // getCommissionSummary() for why we trust the stored value.
        $allForTotals = (clone $query)->with(['commissionInsuranceTotals', 'adjustments'])->get();
        // LF-1599: the stored gross, the one the net comes from.
        $totalActiveGross = $allForTotals->sum(fn($c) => $c->displayedGross());
        $totalRetention = (float) $allForTotals->sum('retention_fund');
        $totalRefund = (float) $allForTotals->sum('commission_refund_total');
        $totalBonusRefund = (float) $allForTotals->sum(fn($c) => $c->commissionInsuranceTotals->sum('bonus_refund'));
        $totalNetWithAdjustments = (float) $allForTotals->sum(fn($c) => (float) $c->net_amount + (float) $c->adjustments->sum('amount'));
        $aggregatedTotals = [
            'total_commissions' => $allForTotals->count(),
            'total_api' => round($allForTotals->sum('total_api'), 2),
            'total_gross_commission' => round($totalActiveGross, 2),
            'total_net_amount' => round($totalNetWithAdjustments, 2),
            'total_retention_fund' => round($totalRetention, 2),
            'total_commission_refund' => round($totalRefund, 2),
            'total_charged' => round((float) $allForTotals->sum('total_charged'), 2),
            'total_bonus_receivable' => 0,
            'total_bonus_refund' => round($totalBonusRefund, 2),
        ];

        // Paginate — only load 10 at a time to avoid 429 rate limits
        $perPage = 10;
        $dbCommissions = $query->orderByDesc('year')->orderByDesc('month')
            ->orderByDesc('gross_commission')
            ->paginate($perPage)
            ->withQueryString();

        $commissions = $dbCommissions->through(function ($c) {
            $status = $c->commissionStatus;
            return [
                'id' => $c->id,
                'user_id' => $c->user_id,
                'user_name' => $c->user?->name ?? 'N/A',
                'user_email' => $c->user?->email ?? 'N/A',
                'month' => $c->month,
                'year' => $c->year,
                'status' => $status?->slug ?? 'pending-receipt',
                'status_name' => $status?->name ?? 'Pendente de Recibo',
                'total_api' => (float) $c->total_api,
                'gross_commission' => $c->displayedGross(),
                // Stored net_amount + adjustments.
                'net_amount' => (float) $c->net_amount + (float) $c->adjustments->sum('amount'),
                'retention_fund' => (float) $c->retention_fund,
                'commission_refund_total' => (float) $c->commission_refund_total,
                'total_charged' => (float) $c->total_charged,
                'bonus_receivable' => 0,
                'bonus_refund' => (float) $c->commissionInsuranceTotals->sum('bonus_refund'),
                'has_receipt' => false,
                'is_paid' => $status?->slug === 'paid',
                'receipt_file_name' => null,
                'created_at' => $c->created_at?->toDateTimeString(),
                'is_calculated' => false,
            ];
        });

        // Get all users for filter dropdown
        $allUsers = \App\Models\User::with('roles')
            ->get()
            ->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roles->first()?->display_name ?? 'N/A',
                ];
            })
            ->sortBy('name')
            ->values();

        return Inertia::render('Comissoes/CEODebug', [
            'commissions' => $commissions,
            'users' => $allUsers,
            'aggregatedTotals' => $aggregatedTotals,
            'filters' => [
                'user_id' => $userId,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
        ]);
    }

    /**
     * LF-1652 — «Prémios em atraso». Soma o PRÉMIO comercial (`premium_commercial`)
     * dos recibos em atraso / em cobrança / em anulação / anulados, por agente da
     * apólice. NÃO são as comissões devidas aos agentes: as comissões a guardar
     * são outro ecrã (LF-1651); este mostra o valor das apólices em dívida.
     */
    public function overdueReport()
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Apenas o CEO e a Direção Financeira têm acesso a esta página.');
        }

        $startDate = request()->get('start_date');
        $endDate = request()->get('end_date');

        // Aggregate policy_payments by user for overdue/problematic statuses
        $query = \App\Models\PolicyPayment::with(['policy.user:id,name,email,agent_code'])
            ->whereIn('payment_status', ['overdue', 'in_collection', 'pending_cancellation', 'cancelled']);

        if ($startDate) {
            $query->where('period_from', '>=', $startDate);
        }
        if ($endDate) {
            $query->where('period_from', '<=', $endDate);
        }

        // LF-1652 — sem try/catch: uma consulta falhada rebenta (500, fica no log)
        // em vez de aparecer como «0 € em atraso», que a Direção Financeira leria
        // como «está tudo pago».
        $payments = $query->get();

        // Group by user
        $byUser = $payments->groupBy(function ($payment) {
            return $payment->policy?->user_id;
        })->filter(fn($group, $key) => $key !== null);

        $report = $byUser->map(function ($userPayments, $userId) {
            $user = $userPayments->first()->policy?->user;
            $byStatus = $userPayments->groupBy('payment_status');

            return [
                'user_id' => $userId,
                'user_name' => $user?->name ?? 'N/A',
                'user_email' => $user?->email ?? 'N/A',
                'agent_code' => $user?->agent_code ?? 'N/A',
                'overdue_count' => ($byStatus->get('overdue') ?? collect())->count(),
                'overdue_amount' => round(($byStatus->get('overdue') ?? collect())->sum('premium_commercial'), 2),
                'in_collection_count' => ($byStatus->get('in_collection') ?? collect())->count(),
                'in_collection_amount' => round(($byStatus->get('in_collection') ?? collect())->sum('premium_commercial'), 2),
                'pending_cancellation_count' => ($byStatus->get('pending_cancellation') ?? collect())->count(),
                'pending_cancellation_amount' => round(($byStatus->get('pending_cancellation') ?? collect())->sum('premium_commercial'), 2),
                'cancelled_count' => ($byStatus->get('cancelled') ?? collect())->count(),
                'cancelled_amount' => round(($byStatus->get('cancelled') ?? collect())->sum('premium_commercial'), 2),
                'total_amount' => round($userPayments->sum('premium_commercial'), 2),
                'total_count' => $userPayments->count(),
            ];
        })->sortByDesc('total_amount')->values();

        // Totals
        $totals = [
            'overdue_amount' => $report->sum('overdue_amount'),
            'in_collection_amount' => $report->sum('in_collection_amount'),
            'pending_cancellation_amount' => $report->sum('pending_cancellation_amount'),
            'cancelled_amount' => $report->sum('cancelled_amount'),
            'total_amount' => $report->sum('total_amount'),
            'agents_affected' => $report->count(),
        ];

        return Inertia::render('Comissoes/OverdueReport', [
            'report' => $report,
            'totals' => $totals,
            'filters' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
        ]);
    }

    private function mapTypeToFrontend($type)
    {
        switch ($type) {
            case 'P':
                return 'Exclusivo';
            case 'T':
                return 'Ligado';
            case 'WP':
                return 'Personal Wallet';
            case 'WT':
                return 'Team Wallet';
            default:
                return 'Exclusivo';
        }
    }
}
