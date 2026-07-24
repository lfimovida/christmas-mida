<?php

namespace App\Notifications;

class ProposalRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number'] ?? ('#' . ($this->data['proposal_id'] ?? ''));
        return "Proposta {$ref} Recusada";
    }

    protected function getView(): string
    {
        return 'emails.notifications.proposal-rejected';
    }

    protected function getTypeKey(): string
    {
        return 'proposal_rejected';
    }
}
