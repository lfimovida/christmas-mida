<?php

namespace App\Notifications;

class NewInsuranceProposalNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $consultant = $this->resolveConsultantName();
        $ref = $consultant
            ?: (!empty($this->data['proposal_number']) ? $this->data['proposal_number'] : null);

        return $ref
            ? "Nova Proposta de Seguro — {$ref}"
            : 'Nova Proposta de Seguro';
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





