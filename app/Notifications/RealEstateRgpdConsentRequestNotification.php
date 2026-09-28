<?php

namespace App\Notifications;

class RealEstateRgpdConsentRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Pedido de consentimento RGPD — Processo de Imobiliário Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-rgpd-consent-request';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_rgpd_consent_request';
    }
}
