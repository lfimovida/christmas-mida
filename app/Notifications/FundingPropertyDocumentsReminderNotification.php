<?php

namespace App\Notifications;

/** LF-1460 — o lembrete dos documentos do imóvel em falta (aos 30 dias ou pela gestora). */
class FundingPropertyDocumentsReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Lembrete: documentos do imóvel em falta para a avaliação — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-property-documents-reminder';
    }

    protected function getTypeKey(): string
    {
        return 'funding_property_documents_reminder';
    }
}
