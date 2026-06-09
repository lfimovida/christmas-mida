<?php

namespace App\Imports;

use App\Models\Policy;
use App\Models\PolicyPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Import for "Recibos anulados (3º Etapa)" - Cancelled receipts
 * These receipts have been cancelled and commissions should be refunded
 */
class CancelledReceiptsImport extends RealVidaBaseImport
{
    protected function getPaymentStatus(): string
    {
        return 'cancelled';
    }

    protected function getSourceFileName(): string
    {
        return 'Recibos anulados (3º Etapa)';
    }

    /**
     * Override to also update the policy's cancel_date and stamp the cancellation cycle
     */
    protected function processPayment(Policy $policy, $row): void
    {
        $dueDate     = $this->getFormattedDate($row, 'Data Vencimento');
        $periodFrom  = $this->getFormattedDate($row, 'Data Periodo De');

        // Defensive validation: skip rows where cancel_date is before policy start_date.
        // These are bad RVS rows (e.g., 07/190726 had start=2026-03-31 but cancel=2026-03-19).
        if ($dueDate && $policy->start_date) {
            $cancelDateCarbon = Carbon::parse($dueDate);
            $startDateCarbon = Carbon::parse($policy->start_date);
            if ($cancelDateCarbon->lt($startDateCarbon)) {
                Log::warning("Skipping cancellation for policy {$policy->number}: cancel_date ({$dueDate}) is before start_date ({$policy->start_date})");
                return;
            }
        }

        // First, process the payment as usual (records the annulled receipt / refund)
        parent::processPayment($policy, $row);

        // A single annulled receipt does NOT mean the policy was cancelled — RVS also
        // annuls a receipt when it is reissued/recharged on a still-active policy.
        // Treat the policy as ALIVE if it has a live receipt (paid / in-collection /
        // overdue) for the SAME or a LATER period than this annulled receipt. Those
        // files (Recibos cobrados, Apólices com atraso, Apólices em cobrança) are
        // imported before this one, so the records are already present.
        $hasLiveReceipt = false;
        if ($periodFrom) {
            $hasLiveReceipt = PolicyPayment::where('policy_id', $policy->id)
                ->whereIn('payment_status', ['paid', 'in_collection', 'overdue'])
                ->whereDate('period_from', '>=', $periodFrom)
                ->exists();
        }

        if ($hasLiveReceipt) {
            // Self-heal: undo a cancellation a previous RVS import wrongly stamped.
            // Only touch cancellations WE set (cancellation_cycle_* is populated),
            // never a manual cancel_date.
            if (!is_null($policy->cancel_date) && !is_null($policy->cancellation_cycle_year)) {
                Log::info("Policy {$policy->number}: clearing false cancel_date ({$policy->cancel_date}) — live receipt found on/after {$periodFrom}");
                $policy->update([
                    'cancel_date' => null,
                    'cancellation_cycle_year' => null,
                    'cancellation_cycle_month' => null,
                ]);
            } else {
                Log::info("Policy {$policy->number}: annulled receipt ({$periodFrom}) NOT treated as cancellation — policy still has live receipts");
            }
            return;
        }

        // Genuine cancellation: stamp the policy's cancel_date if not already set.
        if ($dueDate && is_null($policy->cancel_date)) {
            $update = ['cancel_date' => $dueDate];

            // Stamp the cancellation cycle (only if not already set, so re-imports
            // do not reassign an old cancellation to a new cycle)
            if (is_null($policy->cancellation_cycle_year)) {
                $update['cancellation_cycle_year'] = $this->targetYear;
                $update['cancellation_cycle_month'] = $this->targetMonth;
            }

            $policy->update($update);
            \App\Models\PolicyStatusHistory::create([
                'policy_id' => $policy->id,
                'status' => 'cancelled',
                'effective_date' => $dueDate,
                'notes' => "RVS import: Recibos Anulados (cycle {$this->targetYear}/{$this->targetMonth})",
            ]);
            Log::info("Updated cancel_date for policy {$policy->number} to {$dueDate} (cycle {$this->targetYear}/{$this->targetMonth})");
        }
    }
}
