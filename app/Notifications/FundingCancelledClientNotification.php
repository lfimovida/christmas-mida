<?php

namespace App\Notifications;

class FundingCancelledClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // Mesmo mapeamento do template (funding-cancelled-client.blade.php):
        // Descontinuado | Recusado* (RGPD) | resto -> Cancelado.
        $newStage = $this->data['new_stage'] ?? '';
        $label = $newStage === 'Descontinuado'
            ? 'descontinuado'
            : (str_starts_with($newStage, 'Recusado') ? 'recusado' : 'cancelado');
        return "O teu financiamento foi {$label}";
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
