<?php

namespace App\Notifications;

class FundingDocumentsRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $type = $this->data['financing_type'] ?? 'financiamento';
        return "Documentos necessários — {$type}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-request';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_request';
    }
}
