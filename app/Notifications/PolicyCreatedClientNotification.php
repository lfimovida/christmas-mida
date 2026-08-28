<?php

namespace App\Notifications;

class PolicyCreatedClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'O teu seguro está ativo — conta-nos como correu';
    }

    protected function getView(): string
    {
        return 'emails.notifications.policy-created-client';
    }

    protected function getTypeKey(): string
    {
        return 'policy_created_client';
    }
}
