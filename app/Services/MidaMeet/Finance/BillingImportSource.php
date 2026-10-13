<?php

namespace App\Services\MidaMeet\Finance;

/** Future Recall adapter must normalize provider data to this versioned document contract.
 * No network implementation or provider credentials are configured in this phase.
 */
interface BillingImportSource
{
    public function document(): string;
}
