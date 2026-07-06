<?php

namespace App\Notifications;

class FundingDocumentsReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        if (!empty($this->data['is_final_day'])) {
            return 'Último dia — Envio de documentos termina hoje — Grupo L&F';
        }

        return 'Lembrete: documentos em falta no teu processo de crédito — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-reminder';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_reminder';
    }
}
