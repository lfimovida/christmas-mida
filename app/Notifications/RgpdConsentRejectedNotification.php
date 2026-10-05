<?php

namespace App\Notifications;

class RgpdConsentRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // Um ramo por motivo (LF-100469): o que não tinha ramo caía no texto
        // «não recebido em 7 dias», falso para uma retirada.
        return match ($this->data['reason'] ?? null) {
            'client_explicit'                  => 'Proposta recusada — recusou o consentimento RGPD',
            'client_withdrew_post_acceptance'  => 'Consentimento RGPD retirado — processo encerrado',
            'late_addition_explicit'           => 'Consentimento RGPD recusado — não serás incluído no processo',
            default                            => 'Proposta recusada — consentimento RGPD não recebido',
        };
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
