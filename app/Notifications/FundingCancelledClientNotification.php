<?php

namespace App\Notifications;

class FundingCancelledClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $label = ($this->data['new_stage'] ?? '') === 'Descontinuado' ? 'descontinuada' : 'cancelada';
        return "A tua proposta de financiamento foi {$label}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-cancelled-client';
    }

    protected function getTypeKey(): string
    {
        return 'funding_cancelled_client';
    }
}
