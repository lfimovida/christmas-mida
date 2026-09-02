<?php

namespace App\Notifications;

class FundingDeededNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Processo de financiamento escriturado — {$ref}"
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
