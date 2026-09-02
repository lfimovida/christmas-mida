<?php

namespace App\Notifications;

class ProcessNoteAddedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        return $ref
            ? "Nova nota no processo de financiamento {$ref}"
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
