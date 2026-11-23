<?php

namespace App\Notifications;

/** LF-1113 fase 1b — pedido de consentimento RGPD à pessoa de uma proposta de seguro. */
class InsuranceRgpdConsentRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Confira e autorize o tratamento dos seus dados';
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-rgpd-consent-request';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_rgpd_consent_request';
    }
}
