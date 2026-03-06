<?php

namespace App\Http\Controllers;

use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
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
        
        $commissionPolicies = CommissionPolicy::with(['commission.commissionStatus', 'user'])
            ->where('user_id', $user->id)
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
            $monthlySummaries = \App\Models\Commission::with(['commissionStatus', 'commissionInsuranceTotals', 'receipt'])
                ->where('user_id', $user->id)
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
                        'gross_commission' => (float) $commission->gross_commission,
                        'net_amount' => (float) $commission->net_amount,
                        'retention_fund' => (float) $commission->retention_fund,
                        'bonus_receivable' => (float) ($personalTotals->bonus_receivable ?? 0) + (float) ($teamTotals->bonus_receivable ?? 0),
                        'bonus_refund' => (float) ($personalTotals->bonus_refund ?? 0) + (float) ($teamTotals->bonus_refund ?? 0),
                        'has_receipt' => $commission->hasReceipt(),
                        'is_paid' => $commission->isPaid(),
                        'created_at' => $commission->created_at,
                    ];
                });
        }

        $debtBalance = \App\Models\CancellationDebtBalance::latestBalanceFor($user->id);
        $retentionFundTotal = Commission::where('user_id', $user->id)->sum('retention_fund');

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
            'commissionFundingTotals'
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
                    'gross_commission' => (float) $commission->gross_commission,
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

        // Parse date range to get months
        $monthsToCalculate = [];
        if ($startDate && $endDate) {
            $start = \Carbon\Carbon::parse($startDate);
            $end = \Carbon\Carbon::parse($endDate);
            
            $current = $start->copy()->startOfMonth();
            while ($current->lte($end->copy()->endOfMonth())) {
                $monthsToCalculate[] = [
                    'year' => $current->year,
                    'month' => $current->month,
                ];
                $current->addMonth();
            }
        } elseif ($startDate) {
            $start = \Carbon\Carbon::parse($startDate);
            $monthsToCalculate[] = [
                'year' => $start->year,
                'month' => $start->month,
            ];
        } elseif ($endDate) {
            $end = \Carbon\Carbon::parse($endDate);
            $monthsToCalculate[] = [
                'year' => $end->year,
                'month' => $end->month,
            ];
        }

        // Get users to calculate commissions for
        $usersQuery = \App\Models\User::whereHas('roles', function($query) {
            $query->whereIn('name', [
                'Consultant', 
                'TeamDirector', 
                'JuniorDistrictDirector', 
                'Coordinator', 
                'NationalCoordinator', 
                'OperationsDirector'
            ]);
        });

        if ($userId) {
            $usersQuery->where('id', $userId);
        }

        $users = $usersQuery->get();

        $commissions = collect();
        $commissionGenerator = new \App\Services\Commissions\CommissionGenerator();

        // Calculate commissions for each user/month combination
        foreach ($users as $userToCalculate) {
            foreach ($monthsToCalculate as $monthData) {
                try {
                    $role = $userToCalculate->getRoleNames()->first();
                    $commissionClasses = \App\Services\Commissions\GenericCommissionMethods::getCommissionClasses();

                    if (!isset($commissionClasses[$role])) {
                        continue; // Skip users without commission calculator
                    }

                    // Instantiate the calculator
                    $commissionCalculator = new $commissionClasses[$role](
                        $userToCalculate, 
                        $monthData['month'], 
                        $monthData['year']
                    );

                    // Calculate commission (without saving)
                    $currentDate = \Carbon\Carbon::now();
                    $commissionSummary = $commissionCalculator->calculate($userToCalculate, $currentDate);

                    // Transform CommissionSummary to match database format
                    $personalTotals = $commissionSummary->getPersonal();
                    $teamTotals = $commissionSummary->getTeam();
                    
                    // Only include if there's meaningful data
                    $hasData = $commissionSummary->total_api > 0 
                        || $commissionSummary->gross_commission > 0 
                        || $commissionSummary->net_amount > 0
                        || $commissionSummary->commission_refund_total > 0;

                    if ($hasData) {
                        $commissions->push([
                            'id' => 'calculated_' . $userToCalculate->id . '_' . $monthData['year'] . '_' . $monthData['month'],
                            'user_id' => $userToCalculate->id,
                            'user_name' => $userToCalculate->name,
                            'user_email' => $userToCalculate->email,
                            'month' => $monthData['month'],
                            'year' => $monthData['year'],
                            'status' => 'pending-receipt', // Calculated commissions are always pending
                            'status_name' => 'Pendente de Recibo',
                            'total_api' => (float) $commissionSummary->total_api,
                            'gross_commission' => (float) $commissionSummary->gross_commission,
                            'net_amount' => (float) $commissionSummary->net_amount,
                            'retention_fund' => (float) $commissionSummary->retention_fund,
                            'commission_refund_total' => (float) $commissionSummary->commission_refund_total,
                            'total_charged' => (float) $commissionSummary->total_charged,
                            'bonus_receivable' => (float) ($personalTotals->bonus_receivable ?? 0) + (float) ($teamTotals->bonus_receivable ?? 0),
                            'bonus_refund' => (float) ($personalTotals->bonus_refund ?? 0) + (float) ($teamTotals->bonus_refund ?? 0),
                            'has_receipt' => false,
                            'is_paid' => false,
                            'receipt_file_name' => null,
                            'created_at' => \Carbon\Carbon::create($monthData['year'], $monthData['month'], 1)->toDateTimeString(),
                            'is_calculated' => true, // Flag to indicate this is a calculated (not saved) commission
                        ]);
                    }
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error("Error calculating commission for user {$userToCalculate->id}, month {$monthData['month']}/{$monthData['year']}: " . $e->getMessage());
                    // Continue with other users/months
                }
            }
        }

        // Sort commissions
        $commissions = $commissions->sortByDesc(function ($commission) {
            return $commission['year'] . '-' . str_pad($commission['month'], 2, '0', STR_PAD_LEFT);
        })->values();

        // Calculate aggregated totals for the date range
        $aggregatedTotals = [
            'total_commissions' => $commissions->count(),
            'total_api' => $commissions->sum('total_api'),
            'total_gross_commission' => $commissions->sum('gross_commission'),
            'total_net_amount' => $commissions->sum('net_amount'),
            'total_retention_fund' => $commissions->sum('retention_fund'),
            'total_commission_refund' => $commissions->sum('commission_refund_total'),
            'total_charged' => $commissions->sum('total_charged'),
            'total_bonus_receivable' => $commissions->sum('bonus_receivable'),
            'total_bonus_refund' => $commissions->sum('bonus_refund'),
        ];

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
