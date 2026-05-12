<?php

namespace App\Notifications;

class RgpdConsentRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return ($this->data['reason'] ?? null) === 'client_explicit'
            ? 'Proposta recusada — recusou o consentimento RGPD'
            : 'Proposta recusada — consentimento RGPD não recebido';
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-consent-rejected';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_consent_rejected';
    }
}
