<?php

namespace App\Notifications;

/**
 * LF-1773 (19/11) — internal notice: the insurance client refused both email
 * and WhatsApp. Without a policy the proposal was cancelled automatically;
 * with one, nothing was cancelled.
 */
class InsuranceContactRefusedAllNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Seguros: '.($this->data['client_name'] ?? 'o cliente')
            .' recusou todas as formas de contacto — Proposta '.($this->data['proposal_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-contact-refused-all';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_contact_refused_all';
    }
}
