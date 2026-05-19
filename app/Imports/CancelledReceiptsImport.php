<?php

namespace App\Imports;

/**
 * Import for "Recibos anulados (3º Etapa)" - Cancelled receipts.
 * RealVidaPaymentWriter (invoked via shouldStampCancellation) takes care of
 * the cancel_date update and the cancellation-cycle stamping, plus the
 * cancel_date < start_date defensive validation.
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

    protected function shouldStampCancellation(): bool
    {
        return true;
    }
}
