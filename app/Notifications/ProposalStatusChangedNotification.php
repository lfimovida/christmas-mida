<?php

namespace App\Notifications;

class ProposalStatusChangedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $status = $this->data['new_status'] ?? 'alterado';
        return "Estado da Proposta {$status}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.proposal-status-changed';
    }

    protected function getTypeKey(): string
    {
        return 'proposal_status_changed';
    }
}





