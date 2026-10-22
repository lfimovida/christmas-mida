<?php

namespace App\Services\MidaMeet\Finance;

/** Sources normalize local financial evidence to the versioned synthetic document contract.
 * No network implementation or provider credentials are configured in this phase.
 */
interface BillingImportSource
{
    public function document(): string;
}
