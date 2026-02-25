<?php

namespace App\Notifications;

class PdeadsEligibleNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $consultantName = $this->data['consultant_name'] ?? 'Consultor';
        return "Consultor elegível para PDEADS: {$consultantName}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.pdeads-eligible';
    }

    protected function getTypeKey(): string
    {
        return 'pdeads_eligible';
    }
}
