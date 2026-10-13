<?php

namespace App\Services\MidaMeet\Finance;

/** Future adapter for Admin Email Settings / EmailNotificationSetting.
 * Requires approved recipients and trigger policy before implementation/binding.
 * Offline evaluation never resolves or invokes this interface.
 */
interface FinancialAlertDelivery
{
    public function deliver(array $event): void;
}
