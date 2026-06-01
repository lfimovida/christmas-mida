<?php

namespace App\Notifications;

class PolicyStatusChangedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $status = $this->data['new_status'] ?? 'alterado';
        return "Estado da Apólice {$status}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.policy-status-changed';
    }

    protected function getTypeKey(): string
    {
        return 'policy_status_changed';
    }
}
