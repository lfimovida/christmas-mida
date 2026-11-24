<?php

namespace App\Notifications;

/**
 * LF-101106 — «Reenviar pedido» on the holder's RGPD row after the policy was
 * issued: the policy variant of the «proposta recebida» message (same view,
 * same link), with its own row in Admin → Definições de Email and its own
 * WhatsApp template (ProposalReceivedMessage::POLICY_TYPE).
 */
class InsurancePolicyIssuedClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'A tua apólice de seguro — falta um passo';
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-proposal-received-client';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_policy_issued_client';
    }
}
