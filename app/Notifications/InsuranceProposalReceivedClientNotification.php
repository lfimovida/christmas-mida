<?php

namespace App\Notifications;

/**
 * LF-1773 (19/11) — the insurance holder's one message on submit: confirm the
 * data + RGPD and say how they prefer to be contacted (or only the latter,
 * for a company holder or with the RGPD flag off). One link.
 */
class InsuranceProposalReceivedClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // LF-101106 — «Reenviar pedido» after the policy was issued.
        return ! empty($this->data['policy_issued'])
            ? 'A tua apólice de seguro — falta um passo'
            : 'A tua proposta de seguro foi recebida — falta um passo';
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-proposal-received-client';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_proposal_received_client';
    }
}
