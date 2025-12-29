<?php

namespace App\Notifications;

class NewFundingProposalNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova Proposta de Financiamento';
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





