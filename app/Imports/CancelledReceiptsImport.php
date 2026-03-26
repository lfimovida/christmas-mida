<?php

namespace App\Imports;

use App\Models\Policy;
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
     * Override to also update the policy's cancel_date
     */
    protected function processPayment(Policy $policy, $row): void
    {
        // First, process the payment as usual
        parent::processPayment($policy, $row);

        // Then update the policy's cancel_date if not already set
        $dueDate = $this->getFormattedDate($row, 'Data Vencimento');
        
        if ($dueDate && is_null($policy->cancel_date)) {
            $policy->update([
                'cancel_date' => $dueDate
            ]);
            \App\Models\PolicyStatusHistory::create([
                'policy_id' => $policy->id,
                'status' => 'cancelled',
                'effective_date' => $dueDate,
                'notes' => 'RVS import: Recibos Anulados',
            ]);
            Log::info("Updated cancel_date for policy {$policy->number} to {$dueDate}");
        }
    }
}

