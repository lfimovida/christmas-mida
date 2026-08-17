<?php

namespace App\Notifications;

class FundingDocumentsSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Cliente submeteu documentos — Proposta {$ref}"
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
