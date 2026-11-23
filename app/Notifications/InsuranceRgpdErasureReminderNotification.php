<?php

namespace App\Notifications;

/** LF-1773 (A) — internal reminder: an insurance proposal's data has waited 7 days for the team's erasure. */
class InsuranceRgpdErasureReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Seguros: dados por apagar (RGPD) — Proposta '.($this->data['proposal_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-rgpd-erasure-reminder';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_rgpd_erasure_reminder';
    }
}
