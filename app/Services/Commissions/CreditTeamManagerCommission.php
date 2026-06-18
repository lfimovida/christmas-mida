<?php

namespace App\Services\Commissions;

use App\Models\CommissionSetting;
use App\Models\RoleHistory;
use Illuminate\Support\Facades\Log;

/**
 * Gestor(a) de Crédito (CreditTeamManager).
 *
 * Unlike the other roles, her commission is NOT derived from per-policy/per-deed
 * rates. She earns a flat override (default 22.5%, configurable in the commission
 * settings under category "credit_team_override") ON TOP OF the commissions
 * already paid to her whole structure for the month.
 *
 * Base definition (see PR description — flagged for business confirmation):
 *   base = Σ over every member in her subtree of
 *            - that member's full gross commission   (member can_access_insurance = true)
 *            - that member's funding commission only  (member can_access_insurance = false)
 *   override = round(rate * base, 2)
 *
 * Each member's commission is obtained by running that member's own calculator,
 * so the override always tracks whatever the rest of the engine actually pays the
 * team. Summing each member's own gross does not double-count: a consultant's
 * personal commission, the DE's team cut and the DDJ's global cut are all distinct
 * payouts the company already makes for the same production.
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

        // The override is her entire compensation for the structure. Expose the
        // base as total_api for transparency and pay the override as gross == net
        // (the retention-fund mechanism applies to per-policy commissions, not to
        // this override).
        $this->commissionsSummary->total_api = $base;
        $this->commissionsSummary->gross_commission = $override;
        $this->commissionsSummary->net_amount = $override;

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
