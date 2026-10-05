<?php

namespace App\Notifications;

/** LF-1460 — aviso à equipa: o cliente enviou os documentos do imóvel. */
class FundingPropertyDocumentsSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);

        return $ref
            ? "Cliente enviou os documentos do imóvel — Processo {$ref}"
            : 'Cliente enviou os documentos do imóvel';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-property-documents-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'funding_property_documents_submitted';
    }
}
