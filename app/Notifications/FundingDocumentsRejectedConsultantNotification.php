<?php

namespace App\Notifications;

class FundingDocumentsRejectedConsultantNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        return $proposalId
            ? "Documentação devolvida ao cliente — Proposta #{$proposalId}"
            : 'Documentação devolvida ao cliente';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-rejected-consultant';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_rejected_consultant';
    }
}
