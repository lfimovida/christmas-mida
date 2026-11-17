<?php

namespace App\Notifications;

class FundingRgpdSignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        // LF-1494: a company process is signed by its managing partners.
        $who = ! empty($this->data['company_name']) ? 'todos os sócios-gerentes' : 'todos os titulares';

        return $ref
            ? "RGPD assinado por {$who} — Proposta {$ref}"
            : "RGPD assinado por {$who}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-rgpd-signed';
    }

    protected function getTypeKey(): string
    {
        return 'funding_rgpd_signed';
    }
}
