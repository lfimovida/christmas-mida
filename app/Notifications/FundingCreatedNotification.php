<?php

namespace App\Notifications;

class FundingCreatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Financiamento Escriturado';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-created';
    }

    protected function getTypeKey(): string
    {
        return 'funding_created';
    }
}





