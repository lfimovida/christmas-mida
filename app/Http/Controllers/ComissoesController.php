<?php

namespace App\Http\Controllers;

use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ComissoesController extends Controller
{
    public function __invoke()
    {
        $user = Auth::user();
        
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

        // Get monthly commission summaries
        $monthlySummaries = \App\Models\Commission::with(['commissionStatus', 'commissionInsuranceTotals'])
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
                    'created_at' => $commission->created_at,
                ];
            });

        return Inertia::render('Comissoes/Consultor', [
            'commissionPolicies' => $transformedData,
            'pendingReceipt' => $pendingReceipt,
            'pendingPayment' => $pendingPayment,
            'paid' => $paid,
            'monthlySummaries' => $monthlySummaries,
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
