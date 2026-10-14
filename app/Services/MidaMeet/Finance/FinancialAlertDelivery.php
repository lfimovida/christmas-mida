<?php

namespace App\Services\MidaMeet\Finance;

/** Email Settings preparation contract. The current adapter records held attempts only.
 * Real transport requires separately approved recipients, policy and implementation.
 */
interface FinancialAlertDelivery
{
    public function deliver(array $event): void;
}
