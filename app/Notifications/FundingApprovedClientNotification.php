<?php

namespace App\Notifications;

class FundingApprovedClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Boas notícias: o teu crédito foi aprovado';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-approved-client';
    }

    protected function getTypeKey(): string
    {
        return 'funding_approved_client';
    }
}
