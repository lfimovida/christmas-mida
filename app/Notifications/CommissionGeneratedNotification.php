<?php

namespace App\Notifications;

class CommissionGeneratedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $month = $this->data['month'] ?? '';
        $year = $this->data['year'] ?? '';
        return "Comissão Gerada - {$month}/{$year}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.commission-generated';
    }

    protected function getTypeKey(): string
    {
        return 'commission_generated';
    }
}





