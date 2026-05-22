<?php

namespace App\Notifications;

class FundingDocumentsRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $proposalId = $this->data['proposal_id'] ?? null;
        return $proposalId
            ? "Documentos a corrigir — Proposta #{$proposalId}"
            : 'Documentos a corrigir';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-rejected';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_rejected';
    }
}
