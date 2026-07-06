<?php

namespace App\Notifications;

class FundingDocumentsExpiredNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Processo de crédito cancelado — documentos não recebidos — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-expired';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_expired';
    }
}
