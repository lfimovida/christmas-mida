<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\Proposal;
use App\Models\CommissionPolicy;
use App\Models\CommissionReceipt;
use App\Models\ProposalStatus;
use App\Models\PolicyStatus;
use App\Models\CommissionStatus;
use App\Models\BusinessSector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Carbon\Carbon;


class DashboardController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);
        $roles_reference_map = config('lf.role_reference');

        $role_reference = $roles_reference_map[$user_role];
        if ($role_reference != 'people') {
            $target_route = "dashboard." . $role_reference;
            return redirect()->intended(route($target_route));
        }

        // Get API values
        $currentValueAPI = $user->visiblePolicies()
            ->whereNull('cancel_date')
            ->get()
            ->sum(fn($policy) => $policy->totalApi());
        
        $maxValueAPI = config("commissions.insurances.api_for_wallet_unlock.{$user_role}", 20000);

        // Get Funding values
        $currentValueFunding = $user->fundings()->sum('deed_amount');
        $maxValueFunding = 375000; // Fixed target value

        // Get Policy Statuses
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();

        // Get user's policies counts
        $aprovadasCount = $user->policies()
            ->where('policy_status_id', $activeStatus->id ?? 0)
            ->count();
        
        $canceladasCount = $user->policies()
            ->where('policy_status_id', $cancelledStatus->id ?? 0)
            ->count();

        // Get Proposal Statuses
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $fundingSector = BusinessSector::where('slug', 'fundings')->first();
        
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();
        $pendingStatuses = ProposalStatus::where('business_sector_id', $insuranceSector->id ?? 0)
            ->where('slug', 'like', 'insurance-pending%')
            ->pluck('id');

        // Get user's insurance proposals counts
        $negadasCount = $user->proposals()
            ->where('business_sector_id', $insuranceSector->id ?? 0)
            ->where('proposal_status_id', $refusedStatus->id ?? 0)
            ->count();
        
        $pendentesInsuranceCount = $user->proposals()
            ->where('business_sector_id', $insuranceSector->id ?? 0)
            ->whereIn('proposal_status_id', $pendingStatuses)
            ->count();

        // Get Funding Proposal Statuses
        $deededStatus = ProposalStatus::where('slug', 'funding-deeded')->first();
        $pendingDeedStatus = ProposalStatus::where('slug', 'funding-pending-deed')->first();
        $discontinuedStatus = ProposalStatus::where('slug', 'funding-discontinued')->first();
        $fundingPendingStatuses = ProposalStatus::where('business_sector_id', $fundingSector->id ?? 0)
            ->where('slug', 'like', 'funding-pending%')
            ->pluck('id');

        // Get user's funding counts
        $efetuadasCount = $user->fundings()->count(); // Escrituras efetuadas = all fundings
        
        $agendadasCount = $user->proposals()
            ->where('business_sector_id', $fundingSector->id ?? 0)
            ->where('proposal_status_id', $pendingDeedStatus->id ?? 0)
            ->count();

        $escrituradosCount = $user->proposals()
            ->where('business_sector_id', $fundingSector->id ?? 0)
            ->where('proposal_status_id', $deededStatus->id ?? 0)
            ->count();

        $descontinuadosCount = $user->proposals()
            ->where('business_sector_id', $fundingSector->id ?? 0)
            ->where('proposal_status_id', $discontinuedStatus->id ?? 0)
            ->count();

        $pendentesFundingCount = $user->proposals()
            ->where('business_sector_id', $fundingSector->id ?? 0)
            ->whereIn('proposal_status_id', $fundingPendingStatuses)
            ->count();

        $resultados = [
            'api' => [
                'current' => $currentValueAPI,
                'max' => $maxValueAPI
            ],
            'funding' => [
                'current' => $currentValueFunding,
                'max' => $maxValueFunding
            ],
            'policies' => [
                'aprovadas' => $aprovadasCount,
                'canceladas' => $canceladasCount
            ],
            'proposals_insurance' => [
                'negadas' => $negadasCount,
                'pendentes' => $pendentesInsuranceCount
            ],
            'fundings' => [
                'efetuadas' => $efetuadasCount,
                'agendadas' => $agendadasCount
            ],
            'proposals_funding' => [
                'escriturados' => $escrituradosCount,
                'descontinuados' => $descontinuadosCount,
                'pendentes' => $pendentesFundingCount
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'people',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function analyse()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $currentYear = now()->year;
        
        // Get cancelled policies by month for current year
        $cancelados = Policy::whereNotNull('cancel_date')
            ->whereYear('cancel_date', $currentYear)
            ->selectRaw('MONTH(cancel_date) as month, COUNT(*) as count')
            ->groupBy('month')
            ->pluck('count', 'month')
            ->toArray();

        // Get active policies by month for current year (as "recuperados" - recovered/active)
        $recuperados = Policy::whereNull('cancel_date')
            ->whereYear('start_date', $currentYear)
            ->selectRaw('MONTH(start_date) as month, COUNT(*) as count')
            ->groupBy('month')
            ->pluck('count', 'month')
            ->toArray();

        // Fill arrays with 0 for missing months
        $canceladosArray = [];
        $recuperadosArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $canceladosArray[] = $cancelados[$i] ?? 0;
            $recuperadosArray[] = $recuperados[$i] ?? 0;
        }

        // Get proposal statistics
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $approvedStatus = ProposalStatus::where('slug', 'insurance-approved')->first();
        $pendingStatuses = ProposalStatus::where('business_sector_id', $insuranceSector->id)
            ->where('slug', 'like', 'insurance-pending%')
            ->pluck('id');
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();

        $emissoesAceitas = Proposal::where('business_sector_id', $insuranceSector->id)
            ->where('proposal_status_id', $approvedStatus->id)
            ->count();

        $emissoesPendentes = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereIn('proposal_status_id', $pendingStatuses)
            ->count();

        $emissoesNaoAceites = Proposal::where('business_sector_id', $insuranceSector->id)
            ->where('proposal_status_id', $refusedStatus->id)
            ->count();

        // Get weekly data for current month
        $currentMonth = now()->month;
        $currentYear = now()->year;
        
        // Get weeks of current month
        $weeksData = [];
        $weekLabels = ["1ª Semana", "2ª Semana", "3ª Semana", "4ª Semana"];
        
        for ($week = 1; $week <= 4; $week++) {
            $startDay = ($week - 1) * 7 + 1;
            $endDay = min($week * 7, now()->daysInMonth);
            
            $canceladosWeek = Policy::whereNotNull('cancel_date')
                ->whereYear('cancel_date', $currentYear)
                ->whereMonth('cancel_date', $currentMonth)
                ->whereBetween(DB::raw('DAY(cancel_date)'), [$startDay, $endDay])
                ->count();
                
            $recuperadosWeek = Policy::whereNull('cancel_date')
                ->whereYear('start_date', $currentYear)
                ->whereMonth('start_date', $currentMonth)
                ->whereBetween(DB::raw('DAY(start_date)'), [$startDay, $endDay])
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
            'bignumbers' => [
                ['label' => 'Emissões Aceitas', 'value' => str_pad($emissoesAceitas, 3, '0', STR_PAD_LEFT)],
                ['label' => 'Emissões Pendentes de Resposta', 'value' => str_pad($emissoesPendentes, 3, '0', STR_PAD_LEFT)],
                ['label' => 'Emissões Não Aceites', 'value' => str_pad($emissoesNaoAceites, 3, '0', STR_PAD_LEFT)]
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'analyse',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function leads()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // Get business sectors
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $fundingSector = BusinessSector::where('slug', 'fundings')->first();

        // Get proposal statuses for insurance proposals
        $preenchimentoFormulario = Proposal::where('business_sector_id', $insuranceSector->id)->count();
        $aprovadosApresentacao = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'insurance-approved');
            })->count();
        
        // For leads tracking, we'll use different statuses to represent the funnel
        $atenderam1Contacto = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'like', 'insurance-pending%');
            })->count();
            
        $receberam2Contacto = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereHas('status', function($query) {
                $query->whereIn('slug', ['insurance-pending-acceptance', 'insurance-pending-validation']);
            })->count();
            
        $participaramApresentacao = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'insurance-pending-acceptance');
            })->count();
            
        $inscreveramLf = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'insurance-approved');
            })->count();

        // Get proposal statuses for funding proposals
        $preenchimentoFormularioFunding = Proposal::where('business_sector_id', $fundingSector->id)->count();
        $aprovadosApresentacaoFunding = Proposal::where('business_sector_id', $fundingSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'funding-deeded');
            })->count();
        
        $atenderam1ContactoFunding = Proposal::where('business_sector_id', $fundingSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'like', 'funding-pending%');
            })->count();
            
        $receberam2ContactoFunding = Proposal::where('business_sector_id', $fundingSector->id)
            ->whereHas('status', function($query) {
                $query->whereIn('slug', ['funding-pending-acceptance', 'funding-pending-validation']);
            })->count();
            
        $participaramApresentacaoFunding = Proposal::where('business_sector_id', $fundingSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'funding-pending-deed');
            })->count();
            
        $inscreveramLfFunding = Proposal::where('business_sector_id', $fundingSector->id)
            ->whereHas('status', function($query) {
                $query->where('slug', 'funding-deeded');
            })->count();

        $resultados = [
            'recrutamento' => [
                ['title' => 'Preenchimento de Formulário', 'value' => (string)$preenchimentoFormulario],
                ['title' => 'Aprovados para Apresentação', 'value' => (string)$aprovadosApresentacao],
                ['title' => 'Atenderam a 1º Contacto', 'value' => (string)$atenderam1Contacto],
                ['title' => 'Receberam 2º Contacto', 'value' => (string)$receberam2Contacto],
                ['title' => 'Participaram na Apresentação', 'value' => (string)$participaramApresentacao],
                ['title' => 'Inscreveram-se na L&F', 'value' => (string)$inscreveramLf]
            ],
            'produto' => [
                ['title' => 'Preenchimento de Formulário', 'value' => (string)$preenchimentoFormularioFunding],
                ['title' => 'Aprovados para Apresentação', 'value' => (string)$aprovadosApresentacaoFunding],
                ['title' => 'Atenderam a 1º Contacto', 'value' => (string)$atenderam1ContactoFunding],
                ['title' => 'Receberam 2º Contacto', 'value' => (string)$receberam2ContactoFunding],
                ['title' => 'Participaram na Apresentação', 'value' => (string)$participaramApresentacaoFunding],
                ['title' => 'Inscreveram-se na L&F', 'value' => (string)$inscreveramLfFunding]
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'leads',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function contracts()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // Get policy statuses
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();

        // Get proposal statuses for contracts
        $insuranceSector = BusinessSector::where('slug', 'insurances')->first();
        $approvedStatus = ProposalStatus::where('slug', 'insurance-approved')->first();
        $pendingStatuses = ProposalStatus::where('business_sector_id', $insuranceSector->id)
            ->where('slug', 'like', 'insurance-pending%')
            ->pluck('id');
        $refusedStatus = ProposalStatus::where('slug', 'insurance-refused')->first();

        // Calculate contract statistics
        $contratosFinalizados = Policy::where('policy_status_id', $activeStatus->id)->count();
        $contratosPendentes = Proposal::where('business_sector_id', $insuranceSector->id)
            ->whereIn('proposal_status_id', $pendingStatuses)
            ->count();
        $contratosRejeitadosCancelados = Policy::where('policy_status_id', $cancelledStatus->id)->count() +
            Proposal::where('business_sector_id', $insuranceSector->id)
                ->where('proposal_status_id', $refusedStatus->id)
                ->count();

        $resultados = [
            'porcargo' => [
                ['label' => 'Contratos Finalizados', 'value' => (string)$contratosFinalizados],
                ['label' => 'Contratos Pendentes', 'value' => str_pad($contratosPendentes, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => str_pad($contratosRejeitadosCancelados, 2, '0', STR_PAD_LEFT)]
            ],
            'mediadores' => [
                ['label' => 'Contratos Finalizados', 'value' => (string)$contratosFinalizados],
                ['label' => 'Contratos Pendentes', 'value' => str_pad($contratosPendentes, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => str_pad($contratosRejeitadosCancelados, 2, '0', STR_PAD_LEFT)]
            ],
            'pdeads' => [
                ['label' => 'Contratos Finalizados', 'value' => (string)$contratosFinalizados],
                ['label' => 'Contratos Pendentes', 'value' => str_pad($contratosPendentes, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Contratos Rejeitados/ Cancelados', 'value' => str_pad($contratosRejeitadosCancelados, 2, '0', STR_PAD_LEFT)]
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'contracts',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function team()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'team'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function ddjs()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'ddjs'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function des()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'des'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function cs()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'cs'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }

    public function payments()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        $props = [
            'role' => $user_role,
            'reference' => 'payments'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function expenses()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);
        
        $currentYear = now()->year;
        
        // Get commission expenses by month for current year
        $commissionExpenses = CommissionPolicy::whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            ->selectRaw('MONTH(commissions.created_at) as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        // Get cancelled commission expenses by month for current year
        $cancelledExpenses = CommissionPolicy::where('status', 'C')
            ->whereHas('commission', function($query) use ($currentYear) {
                $query->where('year', $currentYear);
            })
            ->selectRaw('MONTH(commissions.created_at) as month, SUM(total_commission) as total')
            ->join('commissions', 'commission_policies.commission_id', '=', 'commissions.id')
            ->groupBy('month')
            ->pluck('total', 'month')
            ->toArray();

        // Fill arrays with 0 for missing months
        $expensesArray = [];
        $cancelledArray = [];
        for ($i = 1; $i <= 12; $i++) {
            $expensesArray[] = round($commissionExpenses[$i] ?? 0, 2);
            $cancelledArray[] = round($cancelledExpenses[$i] ?? 0, 2);
        }

        $resultados = [
            'dash' => [
                'cancelados' => $cancelledArray,
                'recuperados' => $expensesArray,
                'labels' => ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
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

        $props = [
            'role' => $user_role,
            'reference' => 'total'
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
    public function charges()
    {
        $user_role = Auth::user()->getRoleNames()->first();
        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will rbe DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);

        // Get commission statuses
        $paidStatus = CommissionStatus::where('slug', 'paid')->first();
        $pendingReceiptStatus = CommissionStatus::where('slug', 'pending-receipt')->first();
        $pendingPaymentStatus = CommissionStatus::where('slug', 'pending-payment')->first();

        // Get active and cancelled commission policies
        $activeCommissionPolicies = CommissionPolicy::where('status', 'A')->count();
        $cancelledCommissionPolicies = CommissionPolicy::where('status', 'C')->count();

        // Get commission receipts
        $totalReceipts = CommissionReceipt::count();
        $paidReceipts = CommissionReceipt::whereHas('commission', function($query) use ($paidStatus) {
            $query->where('commission_status_id', $paidStatus->id);
        })->count();

        // Calculate total values
        $totalActiveAPI = CommissionPolicy::where('status', 'A')->sum('total_api');
        $totalCancelledAPI = CommissionPolicy::where('status', 'C')->sum('total_api');
        $totalPaidCommissions = CommissionPolicy::whereHas('commission', function($query) use ($paidStatus) {
            $query->where('commission_status_id', $paidStatus->id);
        })->sum('total_commission');

        $resultados = [
            'apolices_recibo_cobranca' => [
                ['label' => 'Apólices', 'value' => (string)$activeCommissionPolicies],
                ['label' => 'Recibos', 'value' => str_pad($totalReceipts, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Valores', 'value' => number_format($totalActiveAPI, 0, ',', '.') . '€']
            ],
            'apolices_anulacao' => [
                ['label' => 'Apólices', 'value' => (string)$cancelledCommissionPolicies],
                ['label' => 'Recibos', 'value' => str_pad($cancelledCommissionPolicies, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Valores', 'value' => number_format($totalCancelledAPI, 0, ',', '.') . '€']
            ],
            'recibos_cobrados' => [
                ['label' => 'Apólices', 'value' => (string)$activeCommissionPolicies],
                ['label' => 'Recibos', 'value' => str_pad($paidReceipts, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Valores', 'value' => number_format($totalPaidCommissions, 0, ',', '.') . '€']
            ],
            'recibos_anulados' => [
                ['label' => 'Apólices', 'value' => (string)$cancelledCommissionPolicies],
                ['label' => 'Recibos', 'value' => str_pad($cancelledCommissionPolicies, 2, '0', STR_PAD_LEFT)],
                ['label' => 'Valores', 'value' => number_format($totalCancelledAPI, 0, ',', '.') . '€']
            ]
        ];

        $props = [
            'role' => $user_role,
            'reference' => 'charges',
            'resultados' => $resultados
        ];

        return Inertia::render('Dashboard/Index', $props);
    }
}
