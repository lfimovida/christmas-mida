<?php

namespace App\Notifications;

class RgpdConsentReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        if (!empty($this->data['is_final_day'])) {
            return 'Último dia — Consentimento RGPD expira hoje — Grupo L&F';
        }

        return 'Lembrete: pedido de consentimento RGPD pendente — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-consent-reminder';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_consent_reminder';
    }
}
