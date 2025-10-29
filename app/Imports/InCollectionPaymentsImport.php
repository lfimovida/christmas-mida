<?php

namespace App\Imports;

/**
 * Import for "Apólices com recibos em cobrança" - Receipts in collection
 * These receipts are in collection process (still unpaid by clients)
 * Should NOT generate commissions until paid
 */
class InCollectionPaymentsImport extends RealVidaBaseImport
{
    protected function getPaymentStatus(): string
    {
        return 'in_collection';
    }

    protected function getSourceFileName(): string
    {
        return 'Apólices com recibos em cobrança (recibos ainda não pagos pelos clientes)';
    }
}

