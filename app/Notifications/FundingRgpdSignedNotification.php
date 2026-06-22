<?php

namespace App\Notifications;

class FundingRgpdSignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        return $proposalId
            ? "RGPD assinado por todos os titulares — Proposta #{$proposalId}"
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
