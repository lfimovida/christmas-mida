<?php

namespace App\Services\Commissions;

use App\Models\CommissionSetting;
use App\Models\ProposalStatus;
use App\Models\RoleHistory;
use Illuminate\Support\Facades\Log;

/**
 * Gestor(a) de Crédito (CreditTeamManager).
 *
 * Her monthly pay has TWO independent parts:
 *
 *   1. PERSONAL PRODUCTION — paid exactly like any other producer. Her own
 *      policies + fundings are run through the standard Consultant calculator
 *      (the same first-year insurance + funding/royal rates, configurable in the
 *      commission settings), so she earns the full producer commission on what
 *      she personally sells/originates. If she is flagged credit-only
 *      (can_access_insurance = false) only her funding production counts.
 *
 *   2. TEAM OVERRIDE — a flat management override (default 0.225%, configurable
 *      under the "credit_team_override" category) on the TOTAL ESCRITURADO of her
 *      whole structure for the month:
 *        base     = Σ deed_amount of every funding deeded in the month across her
 *                   ENTIRE structure — herself + DDJ + DE + consultants
 *        override = round(rate * base, 2)
 *      Only CREDIT counts: the base is the deeded amount (montante escriturado),
 *      never commissions and never the team's insurance production. Her own deeds
 *      are included in the base ("total escriturado"); they also earn her the
 *      normal tiered/royal funding commission in part 1 — production and
 *      management are distinct layers, so this is not double counting. Team
 *      members keep their normal rates; they are untouched here.
 *
 * The two parts are simply summed. The override is not subject to the retention
 * fund (that applies only to her personal production, handled in part 1).
 */
class CreditTeamManagerCommission extends BaseCommissionCalculator
{
    protected function getCommissionRole(): string
    {
        return 'CreditTeamManager';
    }

    public function calculate()
    {
        $rate = CommissionSetting::getCreditTeamOverrideRate('CreditTeamManager', $this->date);

        // Override base = total ESCRITURADO (deed amount) of her whole structure
        // for the month — herself + every descendant. Only credit counts; the
        // team's insurance production never feeds the override.
        $deededStatus = ProposalStatus::where('slug', 'funding-deeded')->first();
        if (!$deededStatus) {
            Log::warning("Funding deeded status not found; CreditTeamManager {$this->user->name} override base = 0");
        }

        $members = $this->collectSubtree($this->user);
        $members[] = $this->user; // "total escriturado" includes her own deeds

        $base = 0.0;
        $override = 0.0;
        $teamOverrideDetail = new \App\Services\Commissions\TeamOverrideDetail();
        $teamOverrideDetail->rate = $rate;

        foreach ($members as $member) {
            $escriturado = $deededStatus
                ? (float) BaseCommissionCalculator::applyFundingMonthFilter(
                    $member->fundings(), $deededStatus, (int) $this->date->year, (int) $this->date->month
                )->sum('deed_amount')
                : 0.0;

            if ($escriturado <= 0) {
                continue;
            }

            $escriturado = round($escriturado, 2);
            $memberOverride = round($rate * $escriturado, 2);
            $base += $escriturado;
            $override += $memberOverride;

            $memberRole = RoleHistory::roleAt($member, $this->date) ?? $member->getRoleNames()->first();

            $teamOverrideDetail->addMember([
                'member_user_id'  => $member->id,
                'member_name'     => $member->name,
                'member_role'     => $memberRole,
                'base_amount'     => $escriturado, // montante escriturado
                'override_rate'   => $rate,
                'override_amount' => $memberOverride,
            ]);
        }

        $base = round($base, 2);
        // Sum the per-member rounded amounts so the persisted gross always matches
        // the itemized rows shown on the receipt.
        $override = round($override, 2);
        $this->commissionsSummary->setTeamOverride($teamOverrideDetail);

        Log::info("CreditTeamManager {$this->user->name}: override {$rate} * total escriturado {$base}€ = {$override}€");

        // -------------------------------------------------------------------
        // Part 1: her own personal production, paid like any other producer.
        // Run the standard Consultant calculator on herself — it computes only
        // personal production (no subtree recursion), using the configurable
        // first-year insurance + funding/royal rates and the retention fund,
        // exactly as it would for a consultant.
        // -------------------------------------------------------------------
        $personalSummary = (new ConsultantCommission($this->user, $this->month, $this->year))->calculate();

        if ($this->user->can_access_insurance) {
            $personalGross = round($personalSummary->gross_commission, 2);
            $personalNet = round($personalSummary->net_amount, 2);
            $personalRetention = round($personalSummary->retention_fund, 2);
        } else {
            // Credit-only Gestora: only her personal funding (credit) production
            // counts; her insurance side is walled off.
            $personalGross = round($personalSummary->getPersonalFunding()->commission_receivable, 2);
            $personalRetention = BaseCommissionCalculator::computeRetentionFund(
                $personalGross, $this->user->id, $this->month, $this->year, $this->date
            );
            $personalNet = round($personalGross - $personalRetention, 2);
        }

        Log::info("CreditTeamManager {$this->user->name}: personal production gross {$personalGross}€ "
            . "(net {$personalNet}€, retention {$personalRetention}€)");

        // -------------------------------------------------------------------
        // Total = personal production (full producer rate) + team override.
        // The override itself is not subject to the retention fund (it is a
        // management override, not a per-policy commission); the retention fund
        // applies only to her personal production, handled above.
        // -------------------------------------------------------------------
        $this->commissionsSummary->total_api = round($base, 2); // expose escriturado base for verification
        $this->commissionsSummary->gross_commission = round($override + $personalGross, 2);
        $this->commissionsSummary->retention_fund = $personalRetention;
        $this->commissionsSummary->net_amount = round($override + $personalNet, 2);

        // Carry over the personal production detail sub-objects so the receipt
        // shows itemized policies/fundings. Guard credit-only case: insurance
        // sub-objects stay empty, only funding detail is carried.
        if ($this->user->can_access_insurance) {
            $this->commissionsSummary->setPersonal($personalSummary->getPersonal());
            $this->commissionsSummary->setPersonalWallet($personalSummary->getPersonalWallet());
            $this->commissionsSummary->setTeamWallet($personalSummary->getTeamWallet());
        }
        $this->commissionsSummary->setPersonalFunding($personalSummary->getPersonalFunding());

        return $this->commissionsSummary;
    }

    /**
     * Every descendant of $user at the commission date (direct + indirect),
     * resolved through the historical Supervision table so regenerations of past
     * months use the structure as it was then.
     *
     * @return \App\Models\User[]
     */
    private function collectSubtree($user): array
    {
        $members = [];
        foreach ($user->subordinatesAt($this->date) as $sub) {
            $members[] = $sub;
            foreach ($this->collectSubtree($sub) as $deeper) {
                $members[] = $deeper;
            }
        }
        return $members;
    }
}
