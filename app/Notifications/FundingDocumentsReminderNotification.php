<?php

namespace App\Notifications;

class FundingDocumentsReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // A returned process owes corrections, not a first submission — saying
        // "documentos em falta" to someone who already sent everything is the
        // fastest way to have the email ignored.
        $isReturned = !empty($this->data['is_returned']);

        if (!empty($this->data['is_final_day'])) {
            return $isReturned
                ? 'Último dia — Correção de documentos termina hoje — Grupo L&F'
                : 'Último dia — Envio de documentos termina hoje — Grupo L&F';
        }

        return $isReturned
            ? 'Lembrete: documentos por corrigir no teu processo de crédito — Grupo L&F'
            : 'Lembrete: documentos em falta no teu processo de crédito — Grupo L&F';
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
