<?php

namespace App\Notifications;

/** LF-1113 fase 1b — aviso interno: uma pessoa recusou (ou retirou) o consentimento RGPD de uma proposta de seguro. */
class InsuranceRgpdConsentRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $verb = ! empty($this->data['withdrawn']) ? 'retirou' : 'recusou';

        return 'Seguros: ' . ($this->data['client_name'] ?? 'a pessoa') . ' ' . $verb
            . ' o consentimento RGPD — Proposta ' . ($this->data['proposal_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-rgpd-consent-rejected';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_rgpd_consent_rejected';
    }
}
