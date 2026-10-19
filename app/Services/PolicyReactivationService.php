<?php

namespace App\Services;

use App\Models\CommissionPolicy;
use App\Models\Policy;
use App\Models\PolicyPayment;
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
     *                                    again. The anuladas list sync passes
     *                                    businessDateOfReturn(); null means "today", the
     *                                    business date of the manual action. The moment of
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
     * LF-100262 — the day a REALLY cancelled policy became active again, per
     * the receipts, and never before its own cancellation (review E of #540,
     * MED-2: a return dated before the 'cancelled' row would read as
     * cancelled forever in statusAt(), open no wallet catch-up and count the
     * recovery in the wrong month).
     *
     * A PAID receipt proves the return when it covers a period that starts
     * on/after the cancellation, or when it is for the cancel month and was
     * paid AFTER the cancellation (a list-sync cancellation is dated the sync
     * day, mid-month; that month's receipt paid later means it came back that
     * month — dated the cancel day). A receipt already paid before the
     * cancellation proves nothing. Paid only: in_collection/overdue receipts
     * linger on genuinely cancelled policies. No such receipt → $fallback
     * (the sync day: the first day we know it is back). Never later than
     * $fallback — a future period paid in advance does not postpone a return
     * we already observed.
     *
     * Must be read BEFORE reactivate() clears cancel_date.
     */
    public static function businessDateOfReturn(Policy $policy, Carbon $fallback): Carbon
    {
        $fallback = $fallback->copy()->startOfDay();
        if ($policy->cancel_date === null) {
            return $fallback;
        }
        $cancel = Carbon::parse($policy->cancel_date)->startOfDay();

        $firstPeriod = PolicyPayment::where('policy_id', $policy->id)
            ->where('payment_status', 'paid')
            ->whereDate('period_from', '>=', $cancel->toDateString())
            ->min('period_from');
        $paidAfterInCancelMonth = PolicyPayment::where('policy_id', $policy->id)
            ->where('payment_status', 'paid')
            ->whereDate('period_from', '>=', $cancel->copy()->startOfMonth()->toDateString())
            ->whereDate('period_from', '<', $cancel->toDateString())
            ->whereDate('payment_date', '>', $cancel->toDateString())
            ->exists();

        $date = $paidAfterInCancelMonth
            ? $cancel
            : ($firstPeriod !== null ? Carbon::parse($firstPeriod)->startOfDay() : $fallback);

        $date = $date->lt($fallback) ? $date : $fallback;

        return $date->lt($cancel) ? $cancel : $date;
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
