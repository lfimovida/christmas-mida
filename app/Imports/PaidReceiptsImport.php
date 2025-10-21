<?php

namespace App\Imports;

/**
 * Import for "Recibos cobrados" - Paid receipts
 * These receipts have been confirmed as paid and should generate commissions
 */
class PaidReceiptsImport extends RealVidaBaseImport
{
    protected function getPaymentStatus(): string
    {
        return 'paid';
    }

    protected function getSourceFileName(): string
    {
        return 'Recibos cobrados (confirmar pagamento de carteira e 1º ano)';
    }
}

