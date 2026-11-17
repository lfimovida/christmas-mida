<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class PolicyStatusHistory extends Model
{
    /**
     * Note stamped by rvs:sync-policy-statuses on cancellations it registers.
     * Cancellations carrying this note come from the PORTAL's authoritative
     * anuladas list — the receipt-level "false cancellation" self-heal in
     * RealVidaPaymentWriter must never undo them.
     */
    public const NOTE_RVS_LIST_SYNC = 'Anulada — sincronização lista RVS';

    /**
     * LF-100262 — note on the 'active' row RealVidaPaymentWriter writes when it
     * lifts a FALSE cancellation (an annulled receipt reissued on a policy that
     * never left). Deliberately not 'reactivated': André 05/10 — «Recuperados»
     * and the LF-150 'R' credit count only real recoveries.
     */
    public const NOTE_FALSE_CANCELLATION_LIFTED = 'RVS import: falso cancelamento levantado — recibo em vigor para o mesmo período';

    protected $guarded = [];

    protected $casts = [
        'effective_date' => 'date',
    ];

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    public function changedByUser()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /**
     * Get the status of a policy at a specific date.
     * Returns 'active', 'cancelled', or null if no history.
     */
    public static function statusAt(Policy $policy, Carbon $date): ?string
    {
        $entry = self::where('policy_id', $policy->id)
            ->where('effective_date', '<=', $date)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();

        if (!$entry) {
            return null;
        }

        // 'reactivated' means the policy is active again
        return $entry->status === 'cancelled' ? 'cancelled' : 'active';
    }

    /**
     * Check if a policy was active during a specific month.
     */
    public static function wasActiveInMonth(Policy $policy, int $month, int $year): bool
    {
        $endOfMonth = Carbon::create($year, $month)->endOfMonth();
        $status = self::statusAt($policy, $endOfMonth);

        // If no history, fall back to checking cancel_date
        if ($status === null) {
            return !$policy->cancel_date || Carbon::parse($policy->cancel_date)->greaterThan($endOfMonth);
        }

        return $status === 'active';
    }

    /**
     * Get missed wallet renewal months between cancellation and reactivation.
     * Returns an array of [month, year] pairs.
     */
    public static function getMissedWalletMonths(Policy $policy, Carbon $targetDate): array
    {
        $histories = self::where('policy_id', $policy->id)
            ->orderBy('effective_date')
            ->orderBy('id')
            ->get();

        if ($histories->isEmpty()) {
            return [];
        }

        $missedMonths = [];

        // Find cancellation → reactivation pairs
        $cancelDate = null;
        foreach ($histories as $entry) {
            if ($entry->status === 'cancelled') {
                $cancelDate = $entry->effective_date;
            } elseif ($entry->status === 'active') {
                // LF-100262: a lifted false cancellation — that cancellation
                // never happened, so it opens no missed-months window.
                $cancelDate = null;
            } elseif ($entry->status === 'reactivated' && $cancelDate) {
                $reactivateDate = $entry->effective_date;

                // Collect months between cancellation and reactivation
                $current = $cancelDate->copy()->startOfMonth();
                $end = $reactivateDate->copy()->startOfMonth();

                while ($current->lte($end) && $current->lte($targetDate)) {
                    // Only include months where the policy would have been 12+ months old
                    $policyStart = Carbon::parse($policy->start_date);
                    if ($policyStart->diffInMonths($current->copy()->endOfMonth()) >= 12) {
                        $missedMonths[] = [
                            'month' => $current->month,
                            'year' => $current->year,
                        ];
                    }
                    $current->addMonth();
                }

                $cancelDate = null;
            }
        }

        return $missedMonths;
    }
}
