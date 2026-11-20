<?php

namespace App\Notifications;

class NewLeadCreatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // LF-100637 — casou com uma lead aberta sem prova: não é uma lead nova.
        if (! empty($this->data['contacts_unconfirmed'])) {
            return 'Simulação por Confirmar';
        }

        return 'Nova Lead Criada - Simulação';
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-lead-created';
    }

    protected function getTypeKey(): string
    {
        return 'new_lead_created';
    }
}





