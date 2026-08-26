<?php

namespace App\Notifications;

class NewFundingProposalNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $client = $this->resolveClientName();
        $ref = $client
            ?: (!empty($this->data['proposal_number']) ? $this->data['proposal_number'] : null);

        return $ref
            ? "Nova Proposta de Financiamento — {$ref}"
            : 'Nova Proposta de Financiamento';
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-funding-proposal';
    }

    protected function getTypeKey(): string
    {
        return 'new_funding_proposal';
    }
}





