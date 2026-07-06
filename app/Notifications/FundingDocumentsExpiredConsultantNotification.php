<?php

namespace App\Notifications;

class FundingDocumentsExpiredConsultantNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Processo cancelado automaticamente — documentos não recebidos';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-expired-consultant';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_expired_consultant';
    }
}
