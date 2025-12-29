<?php

namespace App\Notifications;

class NewLeadCreatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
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





