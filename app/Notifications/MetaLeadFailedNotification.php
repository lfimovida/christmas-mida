<?php

namespace App\Notifications;

/**
 * LF-100054 (revisão #842) — uma lead da Meta falhou todas as tentativas de
 * entrar no Centro de Leads. Só ids e o código do erro: nunca dados da pessoa.
 * Enviado pelo EmailNotificationService ('meta_lead_failed').
 */
class MetaLeadFailedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Lead da Meta por tratar (falhou)';
    }

    protected function getView(): string
    {
        return 'emails.notifications.meta-lead-failed';
    }

    protected function getTypeKey(): string
    {
        return 'meta_lead_failed';
    }
}
