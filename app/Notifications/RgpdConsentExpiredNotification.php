<?php

namespace App\Notifications;

class RgpdConsentExpiredNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Consentimento RGPD expirado — proposta recusada';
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
