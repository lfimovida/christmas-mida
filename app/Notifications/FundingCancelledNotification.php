<?php

namespace App\Notifications;

class FundingCancelledNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        $label = ($this->data['new_stage'] ?? '') === 'Descontinuado' ? 'descontinuado' : 'cancelado';
        return $ref
            ? "Processo de financiamento {$label} — {$ref}"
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
