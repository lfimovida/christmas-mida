<?php

namespace App\Notifications;

class FundingDocumentsRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Documentos a corrigir — Proposta {$ref}"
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
