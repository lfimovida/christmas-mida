<?php

namespace App\Notifications;

class RgpdConsentExpiredNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return match ($this->data['reason'] ?? null) {
            'client_explicit'                  => 'Cliente recusou o consentimento RGPD — proposta recusada',
            'client_withdrew_post_acceptance'  => 'Cliente retirou o consentimento RGPD — dados removidos',
            'client_withdrew_partial'          => 'Cliente retirou o consentimento RGPD num crédito escriturado — marketing, WhatsApp e Mida parados',
            'late_addition_explicit'           => ucfirst($this->data['holder_noun'] ?? 'titular') . ' acrescentado recusou o RGPD — o processo mantém-se',
            default                            => 'Consentimento RGPD expirado — proposta recusada',
        };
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
