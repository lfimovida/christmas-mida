<?php

namespace App\Notifications;

class ProposalApprovedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number'] ?? ('#' . ($this->data['proposal_id'] ?? ''));
        return "Proposta {$ref} Aprovada";
    }

    protected function getView(): string
    {
        return 'emails.notifications.proposal-approved';
    }

    protected function getTypeKey(): string
    {
        return 'proposal_approved';
    }
}
