<?php

namespace App\Notifications;

class FundingRgpdSignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "RGPD assinado por todos os titulares — Proposta {$ref}"
            : 'RGPD assinado por todos os titulares';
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
