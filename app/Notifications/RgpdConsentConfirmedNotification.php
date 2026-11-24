<?php

namespace App\Notifications;

class RgpdConsentConfirmedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // LF-100646: o novo link, depois de corrigido o email de quem já assinou.
        return ! empty($this->data['link_reissued']) ? 'Email atualizado — Grupo L&F' : 'Consentimento registado — Grupo L&F';
    }

    protected function getView(): string
    {
        return ! empty($this->data['link_reissued']) ? 'emails.notifications.rgpd-link-reissued' : 'emails.notifications.rgpd-consent-confirmed';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_consent_confirmed';
    }
}
