<?php

namespace App\Notifications;

class PolicyCreatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova Apólice Criada';
    }

    protected function getView(): string
    {
        return 'emails.notifications.policy-created';
    }

    protected function getTypeKey(): string
    {
        return 'policy_created';
    }
}





