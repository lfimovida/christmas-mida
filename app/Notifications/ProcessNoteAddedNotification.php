<?php

namespace App\Notifications;

class ProcessNoteAddedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? $this->data['proposal_id'] ?? null;
        return $number
            ? "Nova nota no processo de financiamento #{$number}"
            : "Nova nota num processo de financiamento";
    }

    protected function getView(): string
    {
        return 'emails.notifications.process-note-added';
    }

    protected function getTypeKey(): string
    {
        return 'process_note_added';
    }
}
