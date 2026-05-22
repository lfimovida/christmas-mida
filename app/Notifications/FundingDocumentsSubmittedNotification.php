<?php

namespace App\Notifications;

class FundingDocumentsSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        return $proposalId
            ? "Cliente submeteu documentos — Proposta #{$proposalId}"
            : 'Cliente submeteu documentos da proposta';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_submitted';
    }
}
