<?php

namespace App\Notifications;

class FundingDocumentsApprovedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Documentação validada — Proposta {$ref}"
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
