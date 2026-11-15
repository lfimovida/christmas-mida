<?php

namespace App\Notifications;

/**
 * LF-1112 — escritura agendada: o cliente recebe os contactos do gestor do
 * banco escolhido, para tratar com ele o que o dia da escritura pede.
 */
class FundingDeedScheduledClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Escritura agendada — os contactos do teu gestor no banco';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-deed-scheduled-client';
    }

    protected function getTypeKey(): string
    {
        return 'funding_deed_scheduled_client';
    }
}
