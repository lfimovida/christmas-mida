<?php

namespace App\Services\Commissions;

use App\Models\CommissionSetting;
use App\Models\Funding;
use App\Models\ProposalStatus;
use Illuminate\Support\Facades\Log;

/**
 * Gestor(a) de Crédito (CreditTeamManager) — assignment-based model (LF-148).
 *
 * Her monthly pay has TWO independent parts:
 *
 *   1. PERSONAL PRODUCTION — CREDIT ONLY. Only her own funding (escriturado)
 *      production counts, at the standard producer funding/royal rates. She
 *      NEVER earns insurance commission, even if she can access the insurance
 *      modules (can_access_insurance) — a Gestora de Crédito is paid on credit.
 *      The retention fund applies to this part exactly like any producer.
 *
 *   2. PER-PROCESS FEE — a flat fee (default 0.25%, configurable under the
 *      "credit_gc_process_fee" category, and overridable per GC via an
 *      exception row in that same category) on the deed amount of every credit
 *      process ASSIGNED to her (proposals.credit_manager_id = her) that hits
 *      the commission trigger in the month. The trigger is the exact same
 *      mechanism the funding commissions use: the explicit
 *      commission_month/commission_year chosen by the financeira, falling back
 *      to the month the proposal reached "funding-deeded"
 *      (BaseCommissionCalculator::applyFundingMonthFilter). It does not matter
 *      who produced the process — assignment is what pays. NO retention is
 *      withheld on this fee.
 *
 *      This replaces the pre-LF-148 structure-based 22.5%/0.225% override
 *      (credit_team_override) — the supervisor-chain subtree no longer feeds
 *      anything here.
 *
 * The two parts are simply summed. When the GC also originated the process
 * herself, part 1 pays her the normal production commission AND part 2 pays
 * the assignment fee — production and case management are distinct layers.
 */
class CreditTeamManagerCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'CreditTeamManager';
    }

    public function calculate()
    {
        // Role-wide rate unless this GC has an exception configured for her.
        $rate = CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', $this->date, $this->user);

        $deededStatus = ProposalStatus::where('slug', 'funding-deeded')->first();
        if (!$deededStatus) {
            Log::warning("Funding deeded status not found; CreditTeamManager {$this->user->name} process-fee base = 0");
        }

        // Every funding whose proposal is assigned to this GC and hit the
        // commission trigger in the month — same detection as the producer
        // funding commissions (explicit commission month, else deeded month).
        $assignedFundings = collect();
        if ($deededStatus) {
            $assignedFundings = BaseCommissionCalculator::applyFundingMonthFilter(
                Funding::query()
                    ->whereHas('proposal', function ($q) {
                        $q->where('credit_manager_id', $this->user->id);
                    })
                    ->with('proposal'),
                $deededStatus,
                (int) $this->date->year,
                (int) $this->date->month
            )->get();
        }

        $base = 0.0;
        $fee = 0.0;
        $feeDetail = new TeamOverrideDetail();
        $feeDetail->rate = $rate;

        foreach ($assignedFundings as $funding) {
            $deedAmount = round((float) $funding->deed_amount, 2);
            if ($deedAmount <= 0) {
                continue;
            }

            $processFee = round($rate * $deedAmount, 2);
            $base += $deedAmount;
            $fee += $processFee;

            // Reuses the commission_team_overrides itemization (receipt rows):
            // one row per assigned process instead of one per team member.
            $feeDetail->addMember([
                'member_user_id'  => $funding->user_id,
                'member_name'     => 'Processo ' . ($funding->proposal?->number ?: ('GC ' . $funding->proposal_id)),
                'member_role'     => 'Processo atribuído',
                'base_amount'     => $deedAmount,
                'override_rate'   => $rate,
                'override_amount' => $processFee,
            ]);
        }

        $base = round($base, 2);
        // Sum the per-process rounded amounts so the persisted gross always
        // matches the itemized rows shown on the receipt.
        $fee = round($fee, 2);
        $this->commissionsSummary->setTeamOverride($feeDetail);

        Log::info("CreditTeamManager {$this->user->name}: process fee {$rate} * assigned escriturado {$base}€ = {$fee}€ "
            . "({$assignedFundings->count()} funding(s))");

        // -------------------------------------------------------------------
        // Part 1: her own personal production, paid like any other producer.
        // Run the standard Consultant calculator on herself — it computes only
        // personal production (no subtree recursion), using the configurable
        // first-year insurance + funding/royal rates and the retention fund,
        // exactly as it would for a consultant.
        // -------------------------------------------------------------------
        $personalSummary = (new ConsultantCommission($this->user, $this->month, $this->year))->calculate();

        // Credit only: her personal commission is just her own funding
        // (escriturado) production — insurance never counts, regardless of the
        // can_access_insurance flag. A Gestora de Crédito is paid on credit.
        $personalGross = round($personalSummary->getPersonalFunding()->commission_receivable, 2);

        // -------------------------------------------------------------------
        // Total = personal production (full producer rate) + per-process fee.
        // The retention fund applies ONLY to the personal production — the
        // assignment fee is retention-free.
        // -------------------------------------------------------------------
        $totalGross = round($fee + $personalGross, 2);
        $personalRetention = BaseCommissionCalculator::computeRetentionFund(
            $personalGross, $this->user->id, $this->month, $this->year, $this->date
        );
        $totalNet = round($totalGross - $personalRetention, 2);

        Log::info("CreditTeamManager {$this->user->name}: gross {$totalGross}€ "
            . "(personal {$personalGross}€ + process fee {$fee}€), retention {$personalRetention}€ (personal only), net {$totalNet}€");

        $this->commissionsSummary->total_api = round($base, 2); // expose assigned escriturado base for verification
        $this->commissionsSummary->gross_commission = $totalGross;
        $this->commissionsSummary->retention_fund = $personalRetention;
        $this->commissionsSummary->net_amount = $totalNet;

        // Credit-only receipt detail: carry the funding items only. The
        // insurance / wallet sub-objects are never part of her commission.
        $this->commissionsSummary->setPersonalFunding($personalSummary->getPersonalFunding());

        return $this->commissionsSummary;
    }
}
