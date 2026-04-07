<?php

namespace App\Imports;

use App\Models\Policy;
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
        $dueDate = $this->getFormattedDate($row, 'Data Vencimento');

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

        // First, process the payment as usual
        parent::processPayment($policy, $row);

        // Then update the policy's cancel_date if not already set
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
