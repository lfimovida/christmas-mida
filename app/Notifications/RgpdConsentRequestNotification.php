<?php

namespace App\Notifications;

class RgpdConsentRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Pedido de consentimento RGPD — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-consent-request';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_consent_request';
    }
}
