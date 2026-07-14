<?php

namespace App\Notifications;

class FundingDeededClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'O teu financiamento foi escriturado';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-deeded-client';
    }

    protected function getTypeKey(): string
    {
        return 'funding_deeded_client';
    }
}
