<?php

namespace App\Notifications;

class ProcessAssignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? null;
        return $number
            ? "Processo de financiamento atribuído — {$number}"
            : 'Processo de financiamento atribuído';
    }

    protected function getView(): string
    {
        return 'emails.notifications.process-assigned';
    }

    protected function getTypeKey(): string
    {
        return 'process_assigned';
    }
}
