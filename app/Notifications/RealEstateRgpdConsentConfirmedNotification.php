<?php

namespace App\Notifications;

class RealEstateRgpdConsentConfirmedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // LF-100646: o novo link, depois de corrigido o email de quem já assinou.
        return ! empty($this->data['link_reissued']) ? 'Email atualizado — Grupo L&F' : 'Consentimento RGPD registado — Grupo L&F';
    }

    protected function getView(): string
    {
        return ! empty($this->data['link_reissued']) ? 'emails.notifications.rgpd-link-reissued' : 'emails.notifications.real-estate-rgpd-consent-confirmed';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_rgpd_consent_confirmed';
    }
}
