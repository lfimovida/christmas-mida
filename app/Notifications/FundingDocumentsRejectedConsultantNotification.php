<?php

namespace App\Notifications;

class FundingDocumentsRejectedConsultantNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Documentação devolvida ao cliente — Proposta {$ref}"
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
