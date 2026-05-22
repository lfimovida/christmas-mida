<?php

namespace App\Notifications;

class RgpdConsentConfirmedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Consentimento registado — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-consent-confirmed';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_consent_confirmed';
    }
}
