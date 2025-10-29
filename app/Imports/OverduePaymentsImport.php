<?php

namespace App\Imports;

/**
 * Import for "Apólices com atraso de pagamento (1º Etapa)" - Overdue payments
 * These receipts are overdue but not yet in collection process
 * Should NOT generate commissions until paid
 */
class OverduePaymentsImport extends RealVidaBaseImport
{
    protected function getPaymentStatus(): string
    {
        return 'overdue';
    }

    protected function getSourceFileName(): string
    {
        return 'Apólices com atraso de pagamento (1º Etapa)';
    }
}

