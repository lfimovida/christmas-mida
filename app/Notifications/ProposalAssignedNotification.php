<?php

namespace App\Notifications;

class ProposalAssignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? null;
        return $number
            ? "Proposta de seguro atribuída — {$number}"
            : 'Proposta de seguro atribuída';
    }

    protected function getView(): string
    {
        return 'emails.notifications.process-assigned';
    }

    protected function getTypeKey(): string
    {
        return 'proposal_assigned';
    }
}
