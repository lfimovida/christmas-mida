<?php

namespace App\Notifications;

/**
 * LF-258 — issue the day's document to the trainee once they finish the day's test.
 */
class AcademyDayDocumentIssuedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $documentName = $this->data['document_name'] ?? 'Documento da formação';
        return "Documento da formação disponível: {$documentName}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-day-document-issued';
    }

    protected function getTypeKey(): string
    {
        return 'academy_day_document_issued';
    }
}
