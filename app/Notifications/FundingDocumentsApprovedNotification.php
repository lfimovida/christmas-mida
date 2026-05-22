<?php

namespace App\Notifications;

class FundingDocumentsApprovedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        return $proposalId
            ? "Documentação validada — Proposta #{$proposalId}"
            : 'Documentação validada';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-approved';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_approved';
    }
}
