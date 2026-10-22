<?php

namespace App\Imports;

use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatusHistory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Pure DB-write helper shared by the xls importers (RealVidaBaseImport
 * subclasses) and the PDF importer (RealVidaPdfImport). All input-format
 * specifics live in the callers; this class only knows about PolicyPayment,
 * conflict logging, and the cancellation-cycle stamping.
 */
class RealVidaPaymentWriter
{
    public function __construct(
        private readonly int $targetMonth,
        private readonly int $targetYear,
    ) {
    }

    /**
     * Apply a normalised payment row.
     *
     * $paymentData must be the same shape returned by
     * RealVidaBaseImport::extractPaymentData (policy_id, receipt_number,
     * premium_total, premium_commercial, commission_amount, emission_date,
     * period_from, period_to, due_date, payment_date, payment_status,
     * collection_status, cobranca_type, posicao_sdd, days_overdue,
     * policy_type, source_file, import_date).
     *
     * When $stampCancellation is true, also update Policy.cancel_date and
     * stamp cancellation_cycle_year/month (mirrors the legacy
     * CancelledReceiptsImport::processPayment override).
     *
     * Stats keys are incremented in-place: payments_created, payments_updated.
     * Conflicts are logged but never block (RVS is the source of truth).
     */
    public function applyPayment(
        Policy $policy,
        array $paymentData,
        bool $stampCancellation,
        array &$stats,
    ): void {
        $existingPayment = PolicyPayment::where('receipt_number', $paymentData['receipt_number'])->first();

        if ($existingPayment) {
            $this->logConflicts($existingPayment, $paymentData);
            $existingPayment->update($paymentData);
            $stats['payments_updated'] = ($stats['payments_updated'] ?? 0) + 1;
        } else {
            PolicyPayment::create($paymentData);
            $stats['payments_created'] = ($stats['payments_created'] ?? 0) + 1;
        }

        if ($stampCancellation) {
            $this->stampCancellation($policy, $paymentData);
        }

        $policy->updatePaymentStatus();
    }

    /**
     * RVS is the authoritative source for receipts. We never block on a diff
     * — we apply the new values and log the change for an audit trail in
     * laravel.log. See the legacy detectConflicts() comment for rationale.
     */
    private function logConflicts(PolicyPayment $existingPayment, array $newData): void
    {
        $tracked = ['payment_status', 'premium_commercial', 'commission_amount'];
        $changes = [];
        foreach ($tracked as $field) {
            if (isset($newData[$field]) && $existingPayment->$field != $newData[$field]) {
                $changes[$field] = ['previous' => $existingPayment->$field, 'new' => $newData[$field]];
            }
        }
        if ($changes) {
            Log::info("Receipt {$existingPayment->receipt_number}: applying RVS update", [
                'policy'  => $existingPayment->policy->number ?? null,
                'changes' => $changes,
            ]);
        }
    }

    /**
     * LF-100262 — true when the policy was REALLY reactivated (anuladas list
     * sync or the manual route, both through PolicyReactivationService) on or
     * after $cancelDate. An annulled receipt dated on/before that reactivation
     * is the cancellation that was already undone (a re-import of an old
     * cycle), so stamping it again would make the policy flap
     * cancelled → reactivated on every re-run, each flap a new «Recuperado»
     * and a new LF-150 'R' candidate.
     */
    private function reactivatedOnOrAfter(Policy $policy, string $cancelDate): bool
    {
        return PolicyStatusHistory::where('policy_id', $policy->id)
            ->where('status', 'reactivated')
            ->whereDate('effective_date', '>=', Carbon::parse($cancelDate)->toDateString())
            ->exists();
    }

    private function stampCancellation(Policy $policy, array $paymentData): void
    {
        $cancelDate = $paymentData['due_date'] ?? $paymentData['payment_date'] ?? null;

        // Defensive validation, ported from CancelledReceiptsImport: skip
        // rows where cancel_date is before policy start_date (bad RVS rows).
        if ($cancelDate && $policy->start_date) {
            $cancelCarbon = Carbon::parse($cancelDate);
            $startCarbon  = Carbon::parse($policy->start_date);
            if ($cancelCarbon->lt($startCarbon)) {
                Log::warning("Skipping cancellation for policy {$policy->number}: cancel_date ({$cancelDate}) is before start_date ({$policy->start_date})");
                return;
            }
        }

        if (!$cancelDate) {
            return;
        }

        // False-cancellation self-heal (ported from the pre-refactor
        // CancelledReceiptsImport::processPayment — the May 2026 fix). RVS also
        // annuls a receipt when it is reissued/recharged on a STILL-ACTIVE policy,
        // so an annulled receipt is NOT a cancellation when a live receipt
        // (paid / in_collection / overdue) exists for the same or a later period.
        // The annulled receipt itself was just written with status 'cancelled',
        // so it is excluded by the status filter below.
        $periodFrom = $paymentData['period_from'] ?? null;
        if ($periodFrom) {
            $liveReceipts = fn (string $from) => PolicyPayment::where('policy_id', $policy->id)
                ->whereIn('payment_status', ['paid', 'in_collection', 'overdue'])
                ->whereDate('period_from', '>=', $from);
            $hasLiveReceipt = $liveReceipts($periodFrom)->exists();

            if ($hasLiveReceipt) {
                // Cancellations registered from the portal's anuladas list are
                // authoritative — lingering in_collection/overdue receipts on a
                // genuinely cancelled policy prove nothing, so the self-heal
                // must not undo them.
                $latestCancelledNote = \App\Models\PolicyStatusHistory::where('policy_id', $policy->id)
                    ->where('status', 'cancelled')
                    ->orderByDesc('id')
                    ->value('notes');
                if ($latestCancelledNote === \App\Models\PolicyStatusHistory::NOTE_RVS_LIST_SYNC) {
                    Log::info("Policy {$policy->number}: keeping cancel_date — cancellation came from the RVS anuladas list sync");
                    return;
                }

                // Self-heal: undo a cancellation a previous import wrongly stamped.
                // Only touch cancellations WE set (cancellation_cycle_* populated),
                // never a manual cancel_date. A live receipt must also cover the
                // CANCELLATION's own month (LF-100262, rule A2, aligned with
                // André's «considered cancelled and came back»): only then did
                // the policy never leave. A live receipt only for a LATER month
                // means it left and came back — a real recovery, which stays
                // cancelled here until the anuladas list sync records it
                // ('reactivated' + LF-150 'R'). This also keeps an OLD annulled
                // receipt (Jan) re-imported on a policy genuinely cancelled in
                // Jul from lifting it with a March receipt (no flapping), and
                // makes the outcome independent of which job runs first.
                if (!is_null($policy->cancel_date) && !is_null($policy->cancellation_cycle_year)) {
                    $cancelMonthStart = Carbon::parse($policy->cancel_date)->startOfMonth()->toDateString();
                    $cancelMonthEnd = Carbon::parse($policy->cancel_date)->endOfMonth()->toDateString();
                    $coversCancelMonth = $liveReceipts(Carbon::parse($periodFrom)->toDateString())
                        ->whereDate('period_from', '<=', $cancelMonthEnd)
                        ->where(function ($q) use ($cancelMonthStart) {
                            $q->whereDate('period_to', '>=', $cancelMonthStart)
                                ->orWhere(function ($q2) use ($cancelMonthStart) {
                                    $q2->whereNull('period_to')->whereDate('period_from', '>=', $cancelMonthStart);
                                });
                        })
                        ->exists();
                    if (!$coversCancelMonth) {
                        Log::info("Policy {$policy->number}: keeping cancel_date ({$policy->cancel_date}) — no live receipt covers the cancellation's month (annulled receipt {$periodFrom}); a later return is recorded by the anuladas list sync");
                        return;
                    }

                    Log::info("Policy {$policy->number}: clearing false cancel_date ({$policy->cancel_date}) — live receipt found on/after {$periodFrom}");
                    $falseCancelDate = Carbon::parse($policy->cancel_date)->toDateString();
                    $policy->update([
                        'cancel_date'              => null,
                        'cancellation_cycle_year'  => null,
                        'cancellation_cycle_month' => null,
                    ]);
                    // LF-100262 (André 05/10): a false cancellation lifted is NOT
                    // a recovery — the policy never left. Recorded as 'active'
                    // (statusAt() reads it as active from the false cancel date
                    // on), never 'reactivated': «Recuperados» and the LF-150 'R'
                    // credit read only 'reactivated'.
                    PolicyStatusHistory::create([
                        'policy_id'      => $policy->id,
                        'status'         => 'active',
                        'effective_date' => $falseCancelDate,
                        'notes'          => PolicyStatusHistory::NOTE_FALSE_CANCELLATION_LIFTED,
                    ]);
                } else {
                    Log::info("Policy {$policy->number}: annulled receipt ({$periodFrom}) NOT treated as cancellation — policy still has live receipts");
                }

                return;
            }
        }

        if (is_null($policy->cancel_date) && $this->reactivatedOnOrAfter($policy, $cancelDate)) {
            Log::info("Policy {$policy->number}: annulled receipt ({$cancelDate}) NOT stamped — the policy was reactivated on/after it");
            return;
        }

        $update = [];
        if (is_null($policy->cancel_date)) {
            $update['cancel_date'] = $cancelDate;
        }
        // Only set the cycle once so re-imports do not reassign an old
        // cancellation to a new cycle.
        if (is_null($policy->cancellation_cycle_year)) {
            $update['cancellation_cycle_year']  = $this->targetYear;
            $update['cancellation_cycle_month'] = $this->targetMonth;
        }

        if (!empty($update)) {
            $policy->update($update);
            PolicyStatusHistory::create([
                'policy_id'      => $policy->id,
                'status'         => 'cancelled',
                'effective_date' => $cancelDate,
                'notes'          => "RVS import: cancellation (cycle {$this->targetYear}/{$this->targetMonth})",
            ]);
            Log::info("Stamped cancellation for policy {$policy->number} at {$cancelDate} (cycle {$this->targetYear}/{$this->targetMonth})");
        }
    }
}
