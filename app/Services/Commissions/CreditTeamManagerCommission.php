<?php

namespace App\Services\Commissions;

use App\Models\CommissionSetting;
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
 *   2. TEAM OVERRIDE — a flat override (default 22.5%, configurable under the
 *      "credit_team_override" category) ON TOP OF the commissions already paid to
 *      her whole structure for the month:
 *        base = Σ over every member in her SUBTREE of
 *                 - that member's full gross commission   (member can_access_insurance = true)
 *                 - that member's funding commission only  (member can_access_insurance = false)
 *        override = round(rate * base, 2)
 *      Each member's commission is obtained by running that member's own
 *      calculator, so the override always tracks whatever the rest of the engine
 *      actually pays the team. Summing each member's own gross does not
 *      double-count: a consultant's personal commission, the DE's team cut and the
 *      DDJ's global cut are all distinct payouts for the same production.
 *
 * Her own production is paid at the full producer rate (part 1); like any other
 * producer she does NOT additionally earn the management override on her own
 * sales, so her personal production is deliberately NOT folded into the override
 * base. The two parts are simply summed.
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

        $base = 0.0;
        $teamGross = 0.0;
        $teamFundingOnly = 0.0;

        foreach ($this->collectSubtree($this->user) as $member) {
            $summary = $this->summaryForMember($member);
            if ($summary === null) {
                continue;
            }

            $fundingCommission = round(
                $summary->getPersonalFunding()->commission_receivable
                + $summary->getTeamFunding()->commission_receivable,
                2
            );

            if ($member->can_access_insurance) {
                $base += $summary->gross_commission;
                $teamGross += $summary->gross_commission;
            } else {
                $base += $fundingCommission;
                $teamFundingOnly += $fundingCommission;
            }
        }

        $base = round($base, 2);
        $override = round($rate * $base, 2);

        Log::info("CreditTeamManager {$this->user->name}: override {$rate} * base {$base}€ = {$override}€ "
            . "(insurance-enabled members' gross {$teamGross}€, credit-only members' funding {$teamFundingOnly}€)");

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
        $this->commissionsSummary->total_api = round($base + $personalSummary->total_api, 2);
        $this->commissionsSummary->gross_commission = round($override + $personalGross, 2);
        $this->commissionsSummary->retention_fund = $personalRetention;
        $this->commissionsSummary->net_amount = round($override + $personalNet, 2);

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

    private function summaryForMember($member): ?CommissionSummary
    {
        $role = RoleHistory::roleAt($member, $this->date) ?? $member->getRoleNames()->first();
        $classes = GenericCommissionMethods::getCommissionClasses();
        if (!isset($classes[$role])) {
            return null;
        }

        return (new $classes[$role]($member, $this->month, $this->year))->calculate();
    }
}
