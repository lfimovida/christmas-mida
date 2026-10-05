<?php

namespace App\Notifications;

/** LF-1460 — o pedido dos documentos do imóvel ao 1.º titular. */
class FundingPropertyDocumentsRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $bank = trim((string) ($this->data['bank_name'] ?? ''));

        return $bank !== ''
            ? "Documentos do imóvel para a avaliação — {$bank} — Grupo L&F"
            : 'Documentos do imóvel para a avaliação — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-property-documents-request';
    }

    protected function getTypeKey(): string
    {
        return 'funding_property_documents_request';
    }
}
