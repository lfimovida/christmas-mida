<?php

namespace App\Notifications;

class ClientBirthdayUpcomingNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $name = $this->data['client_name'] ?? 'cliente';
        return "Aniversário de cliente — {$name}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.client-birthday-upcoming';
    }

    protected function getTypeKey(): string
    {
        return 'client_birthday_upcoming';
    }
}
