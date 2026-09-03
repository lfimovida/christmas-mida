<?php

namespace App\Notifications;

/**
 * LF-261 — tell the trainee they were automatically moved to the next training
 * after a correctly justified absence.
 */
class AcademyAbsenceAdvancedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Foi movido para a próxima formação';
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-absence-advanced';
    }

    protected function getTypeKey(): string
    {
        return 'academy_absence_advanced';
    }
}
