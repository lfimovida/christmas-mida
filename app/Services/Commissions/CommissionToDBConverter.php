<?php

namespace App\Services\Commissions;

use App\Models\Commission;
use App\Models\CommissionTotal;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use Illuminate\Support\Facades\DB;
use App\Services\Commissions\CommissionSummary;

class CommissionToDBConverter
{
    public static function saveToDatabase(CommissionSummary $commissionSummary, int $userId)
    {
        DB::transaction(function () use ($commissionSummary, $userId) {
            $commission = Commission::create([
                'month' => $commissionSummary->month,
                'year' => $commissionSummary->year,
                'user_id' => $userId,
                'commission_status_id' => CommissionStatus::where('slug', 'pending-receipt')->first()->id,
                'total_api' => $commissionSummary->total_api,
                'gross_commission' => $commissionSummary->gross_commission,
                'retention_fund' => $commissionSummary->retention_fund,
                'net_amount' => $commissionSummary->net_amount,
                'commission_refund_total' => $commissionSummary->commission_refund_total,
                'total_charged' => $commissionSummary->total_charged,
            ]);

            foreach (['P', 'T', 'WP', 'WT'] as $type) {
                self::saveCommissionTotals($commission, $commissionSummary, $type);
                self::savePolicies($commission, $commissionSummary, $type, $userId);
            }
        });
    }

    private static function createCommissionTotal(Commission $commission, $data, string $type)
    {
        CommissionTotal::create([
            'commission_id' => $commission->id,
            'type' => $type,
            'active_api' => $data->active_api,
            'active_charged' => $data->active_charged,
            'commission_receivable' => $data->commission_receivable,
            'bonus_receivable' => $data->bonus_receivable,
            'cancelled_api' => $data->cancelled_api,
            'cancelled_charged' => $data->cancelled_charged,
            'commission_refund' => $data->commission_refund,
            'bonus_refund' => $data->bonus_refund,
        ]);
    }

    private static function saveCommissionTotals(Commission $commission, CommissionSummary $summary, string $type)
    {
        $commissionSources = [
            'P' => ['type' => 'P', 'data' => $summary->getPersonal()],
            'T' => ['type' => 'T', 'data' => $summary->getTeam()],
            'WP' => ['type' => 'WP', 'data' => $summary->getPersonalWallet()],
            'WT' => ['type' => 'WT', 'data' => $summary->getTeamWallet()]
        ];

        if (!isset($commissionSources[$type])) {
            return;
        }

        self::createCommissionTotal($commission, $commissionSources[$type]['data'], $commissionSources[$type]['type']);
    }

    private static function savePolicies(Commission $commission, CommissionSummary $summary, string $type, int $userId)
    {
        $policySources = [
            'P' => ['active' => $summary->getPersonal()->getActivePolicies(), 'cancelled' => $summary->getPersonal()->getCancelledPolicies()],
            'T' => ['active' => $summary->getTeam()->getActivePolicies(), 'cancelled' => $summary->getTeam()->getCancelledPolicies()],
            'WP' => ['active' => $summary->getPersonalWallet()->getActivePolicies(), 'cancelled' => $summary->getPersonalWallet()->getCancelledPolicies()],
            'WT' => ['active' => $summary->getTeamWallet()->getActivePolicies(), 'cancelled' => $summary->getTeamWallet()->getCancelledPolicies()],
        ];


        if (!isset($policySources[$type])) {
            return;
        }
        foreach (['active' => 'A', 'cancelled' => 'C'] as $key => $status) {
            foreach ($policySources[$type][$key] as $policy) {
                self::createPolicy($commission, $policy, $status, $type, $userId);
            }
        }
    }

    private static function createPolicy(Commission $commission, $policy, string $status, string $type, int $userId)
    {
        $policyDBData = $policy['policy'];
        CommissionPolicy::create([
            'commission_id' => $commission->id,
            'status' => $status,
            'type' => $type,
            'policy_number' => $policyDBData->number,
            'start_date' => $policyDBData->start_date,
            'cancel_date' => $policyDBData->cancel_date,
            'nif' => $policyDBData->taxpayer_number,
            'insurance_type' => $policyDBData->insuranceType->acronym,
            'payment_splitting' => $policyDBData->paymentSplitting->name,
            'total_api' => $policy['total_api'],
            'total_commission' => $policy['total_commission'] ?? 0,
            'charged_base_ammount' => $policy['charged_base_ammount'] ?? 0,
            'base_api' => $policy['base_api'] ?? 0,
            'base_rate' => $policy['base_rate'] ?? 0,
            'base_commission' => $policy['base_commission'] ?? 0,
            'charged_complementary_ammount' => $policy['charged_complementary_ammount'] ?? 0,
            'complementary_api' => $policy['complementary_api'] ?? 0,
            'complementary_rate' => $policy['complementary_rate'] ?? 0,
            'complementary_commission' => $policy['complementary_commission'] ?? 0,
            'months_paid' => $policy['months_paid'] ?? 0,
            'user_id' => $userId,
        ]);
    }
}
