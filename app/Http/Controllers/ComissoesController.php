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
            $monthlySummariesQuery = \App\Models\Commission::with(['commissionStatus', 'commissionInsuranceTotals', 'commissionFundingTotals', 'commissionFundings', 'policies', 'receipt'])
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

                    $gross = $commission->getActiveOnlyGrossCommission();
                    $retention = (float) $commission->retention_fund;
                    $refundTotal = (float) $commission->commission_refund_total;
                    $bonusRefundTotal = (float) ($personalTotals->bonus_refund ?? 0) + (float) ($teamTotals->bonus_refund ?? 0);
                    $adjustmentsTotal = (float) $commission->adjustments->sum('amount');
                    $debtDeducted = (float) ($commission->cancellation_debt_deducted ?? 0);
                    $netDisplay = round(max(0,
                        $gross - $retention - $refundTotal - $bonusRefundTotal + $adjustmentsTotal - $debtDeducted
                    ), 2);

                    return [
                        'id' => $commission->id,
                        'month' => $commission->month,
                        'year' => $commission->year,
                        'status' => $commission->commissionStatus->slug ?? 'pending-receipt',
                        'total_api' => (float) $commission->total_api,
                        'gross_commission' => $gross,
                        'net_amount' => $netDisplay,
                        'retention_fund' => $retention,
                        'commission_refund_total' => $refundTotal,
                        'bonus_receivable' => (float) ($personalTotals->bonus_receivable ?? 0) + (float) ($teamTotals->bonus_receivable ?? 0),
                        'bonus_refund' => $bonusRefundTotal,
                        'has_receipt' => $commission->hasReceipt(),
                        'is_paid' => $commission->isPaid(),
                        'created_at' => $commission->created_at,
                    ];
                });
        }

        $debtBalance = \App\Models\CancellationDebtBalance::latestBalanceFor($user->id);
        $retentionFundTotal = (float) ($user->opening_retention_fund ?? 0)
            + (float) Commission::where('user_id', $user->id)->sum('retention_fund');

        return Inertia::render('Comissoes/Consultor', [
            'commissionPolicies' => $transformedData,
            'pendingReceipt' => $pendingReceipt,
            'pendingPayment' => $pendingPayment,
            'paid' => $paid,
            'monthlySummaries' => $monthlySummaries,
            'debtBalance' => round((float) $debtBalance, 2),
            'retentionFundTotal' => round((float) $retentionFundTotal, 2),
        ]);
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
        
        // Only financial role can access
        if (!$user->hasRole('FinancialDirector')) {
            abort(403, 'Only financial role can access this page');
        }

        // Get filters from request
        $userId = request()->get('user_id');
        $startDate = request()->get('start_date');
        $endDate = request()->get('end_date');
        $receiptStatus = request()->get('receipt_status'); // 'with_receipt', 'without_receipt', null
        $paymentStatus = request()->get('payment_status'); // 'paid', 'unpaid', null

        // Build query
        $query = Commission::with([
            'user',
            'commissionStatus',
            'receipt.document',
            'commissionInsuranceTotals',
            'commissionFundingTotals',
            'commissionFundings',
            'policies'
        ]);

        // Filter by user
        if ($userId) {
            $query->where('user_id', $userId);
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

        // Filter by payment status
        if ($paymentStatus) {
            $statusSlug = $paymentStatus === 'paid' ? 'paid' : ($paymentStatus === 'unpaid' ? 'pending-payment' : null);
            if ($statusSlug) {
                $status = CommissionStatus::where('slug', $statusSlug)->first();
                if ($status) {
                    $query->where('commission_status_id', $status->id);
                }
            }
        }

        // Get commissions
        $commissions = $query->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($commission) {
                $personalTotals = $commission->commissionInsuranceTotals->where('type', 'P')->first();
                $teamTotals = $commission->commissionInsuranceTotals->where('type', 'T')->first();
                
                $activeGross = $commission->getActiveOnlyGrossCommission();

                return [
                    'id' => $commission->id,
                    'user_id' => $commission->user_id,
                    'user_name' => $commission->user->name,
                    'user_email' => $commission->user->email,
                    'month' => $commission->month,
                    'year' => $commission->year,
                    'status' => $commission->commissionStatus->slug ?? 'pending-receipt',
                    'status_name' => $commission->commissionStatus->name ?? 'Pendente de Recibo',
                    'total_api' => (float) $commission->total_api,
                    'gross_commission' => $activeGross,
                    'net_amount' => (float) $commission->net_amount,
                    'retention_fund' => (float) $commission->retention_fund,
                    'bonus_receivable' => (float) ($personalTotals->bonus_receivable ?? 0) + (float) ($teamTotals->bonus_receivable ?? 0),
                    'bonus_refund' => (float) ($personalTotals->bonus_refund ?? 0) + (float) ($teamTotals->bonus_refund ?? 0),
                    'has_receipt' => $commission->hasReceipt(),
                    'is_paid' => $commission->isPaid(),
                    'receipt_file_name' => $commission->receipt->file_name ?? null,
                    'created_at' => $commission->created_at,
                ];
            });

        // Get all users for filter dropdown - include all users, not just those with commissions
        // This ensures the selected user appears in the dropdown even if they don't have commissions yet
        $users = \App\Models\User::with('roles')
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

        return Inertia::render('Comissoes/Financial', [
            'commissions' => $commissions,
            'users' => $users,
            'filters' => [
                'user_id' => $userId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'receipt_status' => $receiptStatus,
                'payment_status' => $paymentStatus,
            ],
        ]);
    }

    public function ceoDebug()
    {
        $user = Auth::user();

        // Only CEO and Financial Director roles can access
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Only CEO and Financial Director roles can access this page');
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

        // Aggregated totals — compute active-only gross from loaded relations
        $allForTotals = (clone $query)->with(['commissionInsuranceTotals', 'adjustments'])->get();
        $totalActiveGross = $allForTotals->sum(fn($c) => $c->getActiveOnlyGrossCommission());
        $totalRetention = (float) $allForTotals->sum('retention_fund');
        $totalRefund = (float) $allForTotals->sum('commission_refund_total');
        $totalBonusRefund = (float) $allForTotals->sum(fn($c) => $c->commissionInsuranceTotals->sum('bonus_refund'));
        $totalAdjustments = (float) $allForTotals->sum(fn($c) => $c->adjustments->sum('amount'));
        $totalDebtDeducted = (float) $allForTotals->sum('cancellation_debt_deducted');
        $aggregatedTotals = [
            'total_commissions' => $allForTotals->count(),
            'total_api' => round($allForTotals->sum('total_api'), 2),
            'total_gross_commission' => round($totalActiveGross, 2),
            'total_net_amount' => round(max(0,
                $totalActiveGross - $totalRetention - $totalRefund - $totalBonusRefund + $totalAdjustments - $totalDebtDeducted
            ), 2),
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
            $activeGross = $c->getActiveOnlyGrossCommission();
            $retention = (float) $c->retention_fund;
            $refundTotal = (float) $c->commission_refund_total;
            $bonusRefundTotal = (float) $c->commissionInsuranceTotals->sum('bonus_refund');
            $adjustmentsTotal = (float) $c->adjustments->sum('amount');
            $debtDeducted = (float) ($c->cancellation_debt_deducted ?? 0);
            $netDisplay = round(max(0,
                $activeGross - $retention - $refundTotal - $bonusRefundTotal + $adjustmentsTotal - $debtDeducted
            ), 2);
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
                'gross_commission' => $activeGross,
                'net_amount' => $netDisplay,
                'retention_fund' => $retention,
                'commission_refund_total' => $refundTotal,
                'total_charged' => (float) $c->total_charged,
                'bonus_receivable' => 0,
                'bonus_refund' => $bonusRefundTotal,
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

    public function overdueReport()
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Only CEO and Financial Director roles can access this page');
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

        try {
            $payments = $query->get();
        } catch (\Exception $e) {
            $payments = collect();
            \Illuminate\Support\Facades\Log::error("Overdue report query failed: " . $e->getMessage());
        }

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
