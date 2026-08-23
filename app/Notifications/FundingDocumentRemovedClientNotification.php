<?php

namespace App\Notifications;

class FundingDocumentRemovedClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Documento a reenviar — Proposta {$ref}"
            : 'Documento a reenviar';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-document-removed-client';
    }

    protected function getTypeKey(): string
    {
        return 'funding_document_removed_client';
    }
}
