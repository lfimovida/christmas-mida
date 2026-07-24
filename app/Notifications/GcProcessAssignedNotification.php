<?php

namespace App\Notifications;

/**
 * Sent to the Gestor(a) de Crédito when a credit process is assigned (or
 * reassigned) to her (LF-148). Type key: gc_process_assigned.
 */
class GcProcessAssignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? null;
        return $number
            ? "Processo de crédito atribuído — {$number}"
            : 'Processo de crédito atribuído';
    }

    protected function getView(): string
    {
        return 'emails.notifications.gc-process-assigned';
    }

    protected function getTypeKey(): string
    {
        return 'gc_process_assigned';
    }
}
