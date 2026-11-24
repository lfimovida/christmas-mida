<?php

namespace App\Notifications;

/**
 * LF-101093 — the RGPD request to a person of an insurance proposal did not
 * go out (the relay refused it, the template broke). The consultant who
 * created the proposal is told in the bell, once per request; the card shows
 * the reason and «Reenviar pedido».
 *
 * Bell only: the email is what failed, and no email type exists for this, so
 * `via()` never sends mail and `getView()` is never rendered. Names the
 * person's role, never the person (the bell outlives an RGPD erasure).
 */
class InsuranceRgpdRequestFailedNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return ['database'];
    }

    protected function getSubject(): string
    {
        return 'Pedido RGPD não enviado — proposta ' . ($this->data['proposal_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-rgpd-consent-request';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_rgpd_request_failed';
    }
}
