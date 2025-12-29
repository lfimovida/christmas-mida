<?php

namespace App\Notifications;

class NewInsuranceProposalNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova Proposta de Seguro';
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-insurance-proposal';
    }

    protected function getTypeKey(): string
    {
        return 'new_insurance_proposal';
    }
}





