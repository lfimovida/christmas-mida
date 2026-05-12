<?php

namespace App\Notifications;

class RgpdConsentExpiredNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return ($this->data['reason'] ?? null) === 'client_explicit'
            ? 'Cliente recusou o consentimento RGPD — proposta recusada'
            : 'Consentimento RGPD expirado — proposta recusada';
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-consent-expired';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_consent_expired';
    }
}
