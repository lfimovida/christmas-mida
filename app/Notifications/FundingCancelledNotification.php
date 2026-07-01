<?php

namespace App\Notifications;

class FundingCancelledNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        $label = ($this->data['new_stage'] ?? '') === 'Descontinuado' ? 'descontinuado' : 'cancelado';
        return $proposalId
            ? "Processo de financiamento {$label} — #{$proposalId}"
            : "Processo de financiamento {$label}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-cancelled';
    }

    protected function getTypeKey(): string
    {
        return 'funding_cancelled';
    }
}
