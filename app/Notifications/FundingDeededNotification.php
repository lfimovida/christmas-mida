<?php

namespace App\Notifications;

class FundingDeededNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        return $proposalId
            ? "Processo de financiamento escriturado — #{$proposalId}"
            : "Processo de financiamento escriturado";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-deeded';
    }

    protected function getTypeKey(): string
    {
        return 'funding_deeded';
    }
}
