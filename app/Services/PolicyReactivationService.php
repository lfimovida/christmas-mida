<?php

namespace App\Services;

use App\Models\CommissionPolicy;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * LF-150 — the single place a cancelled policy becomes active again.
 *
 * Extracted verbatim from PolicyController::reactivate so both the manual
 * admin action and the RVS status sync (rvs:sync-policy-statuses) reactivate
 * identically. The caller owns the surrounding transaction / authorization;
 * this service only performs the state change and its side effects.
 */
class PolicyReactivationService
{
    /**
     * @param  Policy     $policy      the (currently cancelled) policy to reactivate
     * @param  User|null  $actor       who triggered it; null for CLI/system contexts
     * @param  string     $originNote  status-history note describing the origin
     * @param  Carbon|null $effectiveDate  BUSINESS date: the day the policy became active
     *                                    again. Callers that know it (an imported payment
     *                                    date) pass it; null means "today", which is the
     *                                    business date of a manual action. The moment of
     *                                    registration is never this field — it is the
     *                                    row's created_at (LF-100262).
     */
    public function reactivate(Policy $policy, ?User $actor, string $originNote, ?Carbon $effectiveDate = null): void
    {
        // Was the policy previously included in commissions as an active row?
        // Keeps the legacy is_reactivated flag meaningful for the wallet catch-up.
        $wasInCommissions = CommissionPolicy::where('policy_number', $policy->number)
            ->where('status', 'A')
            ->exists();

        $policy->update([
            'cancel_date' => null,
            'is_reactivated' => $wasInCommissions, // Legacy flag — kept for backwards compat
        ]);

        $changedBy = $actor?->id ?? self::systemActorId();

        PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'reactivated',
            'effective_date' => ($effectiveDate ?? Carbon::now())->toDateString(),
            'changed_by' => $changedBy,
            'notes' => $originNote !== ''
                ? $originNote
                : ($wasInCommissions
                    ? 'Reativada — comissão 1º ano já paga, elegível para carteira com catch-up'
                    : 'Reativada — sem comissão anterior'),
        ]);

        // Update policy status to active
        $activeStatus = PolicyStatus::where('slug', 'active')->first();
        if ($activeStatus) {
            $policy->update(['policy_status_id' => $activeStatus->id]);
        }

        // Create status history entry for the associated proposal
        if ($policy->proposal_id) {
            $proposal = $policy->proposal()->with('status')->first();
            if ($proposal && $proposal->status) {
                $reactivatedNote = "Apólice {$policy->number} reativada. Data de reativação: " . Carbon::now()->format('d/m/Y H:i:s');
                if ($wasInCommissions) {
                    $reactivatedNote .= " (Comissão 1º ano já paga — elegível para carteira)";
                }
                $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                    'proposal_status_id' => $proposal->status->id,
                    'user_id' => $changedBy,
                    'description' => $reactivatedNote,
                ]));
            }
        }

        // Notify consultant + Admin + CEO of the status change (best effort, excludes the actor)
        try {
            \App\Services\EmailNotificationService::send(
                'policy_status_changed',
                [
                    'policy_number' => $policy->number,
                    'proposal_number' => $policy->proposal?->number,
                    'agent_name' => $policy->user?->name,
                    'old_status' => 'Cancelada',
                    'new_status' => 'Reativada',
                ],
                $policy,
                null,
                $changedBy
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send policy status changed (reactivate) notification: ' . $e->getMessage());
        }
    }

    /**
     * Fallback actor for system/CLI reactivations: the first SuperAdmin, or the
     * lowest-id user if none is seeded. changed_by is nullable, so a wholly
     * empty user table simply records null.
     */
    private static function systemActorId(): ?int
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', 'SuperAdmin'))
            ->orderBy('id')
            ->value('id')
            ?? User::orderBy('id')->value('id');
    }
}
