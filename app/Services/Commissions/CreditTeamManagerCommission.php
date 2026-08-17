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
 *   1. PERSONAL PRODUCTION — CREDIT ONLY. ⚠ TEMPORARILY DISABLED (commented
 *      out in calculate()): while the Gestora de Crédito works with two
 *      accounts, her own angariação is submitted and paid through her
 *      Consultant account, so this GC calculator pays the per-process fee
 *      only. Re-enable when the accounts are merged into one.
 *      When active: only her own funding (escriturado) production counts, at
 *      the standard producer funding percentages. The Royal tier bonus
 *      (Plano de Royals) is a consultant incentive and does NOT apply to a
 *      Gestora de Crédito. She also NEVER earns insurance commission, even
 *      if she can access the insurance modules (can_access_insurance) — a
 *      Gestora de Crédito is paid on credit. The retention fund applies to
 *      this part exactly like any producer.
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
        // Part 1: her own personal production — DISABLED for now.
        //
        // Two-account phase: today the Gestora de Crédito works with two
        // accounts (one GC, one Consultant), so her own angariação is always
        // submitted and paid through the Consultant account. The GC account
        // therefore earns ONLY the per-process fee, and the "Financiamentos
        // Pessoais" section never shows on her receipt.
        //
        // When the client merges the two accounts into one, UNCOMMENT the
        // block below to restore personal production (paid like any producer,
        // Royal tier bonus excluded, retention on the personal part only).
        // -------------------------------------------------------------------
        // $personalSummary = (new ConsultantCommission($this->user, $this->month, $this->year))->calculate();
        //
        // // The Royal tier bonus belongs to the consultants' Plano de Royals —
        // // a Gestora de Crédito does not participate in it. Strip it from the
        // // detail so it reaches neither her gross nor her receipt.
        // $personalFundingDetail = $personalSummary->getPersonalFunding();
        // if ($personalFundingDetail->royal_receivable != 0.0) {
        //     $personalFundingDetail->commission_receivable = round(
        //         $personalFundingDetail->commission_receivable - $personalFundingDetail->royal_receivable,
        //         2
        //     );
        //     $personalFundingDetail->royal_receivable = 0.0;
        // }
        //
        // // Credit only: her personal commission is just her own funding
        // // (escriturado) production — insurance never counts, regardless of the
        // // can_access_insurance flag. A Gestora de Crédito is paid on credit.
        // $personalGross = round($personalSummary->getPersonalFunding()->commission_receivable, 2);
        $personalGross = 0.0;

        // -------------------------------------------------------------------
        // Total = personal production (0 while disabled) + per-process fee.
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

        // Credit-only receipt detail — re-enable together with Part 1 above so
        // the funding items reach the receipt again. The insurance / wallet
        // sub-objects are never part of her commission either way.
        // $this->commissionsSummary->setPersonalFunding($personalSummary->getPersonalFunding());

        return $this->commissionsSummary;
    }
}
