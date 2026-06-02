<?php

namespace App\Notifications;

class ScheduleCreatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $title = $this->data['schedule_title'] ?? 'Agendamento';
        return "Novo agendamento na Academia: {$title}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.schedule-created';
    }

    protected function getTypeKey(): string
    {
        return 'schedule_created';
    }
}
