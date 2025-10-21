<?php

namespace App\Imports;

/**
 * Import for "Apólices em processo de anulação (2º Etapa)" - Policies in cancellation process
 * These policies are being cancelled but not yet finalized
 * Should NOT generate commissions
 */
class CancellationProcessImport extends RealVidaBaseImport
{
    protected function getPaymentStatus(): string
    {
        return 'pending_cancellation';
    }

    protected function getSourceFileName(): string
    {
        return 'Apólices em processo de anulação (2º Etapa)';
    }
}

