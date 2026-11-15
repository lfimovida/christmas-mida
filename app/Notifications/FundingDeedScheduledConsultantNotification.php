<?php

namespace App\Notifications;

/**
 * LF-1112 — escritura agendada: o consultor do processo recebe os mesmos
 * contactos do gestor do banco que foram ao cliente.
 */
class FundingDeedScheduledConsultantNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);

        return $ref
            ? "Escritura agendada — contactos do gestor do banco — Processo {$ref}"
            : 'Escritura agendada — contactos do gestor do banco';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-deed-scheduled-consultant';
    }

    protected function getTypeKey(): string
    {
        return 'funding_deed_scheduled_consultant';
    }
}
