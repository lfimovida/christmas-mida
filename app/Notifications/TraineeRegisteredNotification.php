<?php

namespace App\Notifications;

class TraineeRegisteredNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Bem-vindo(a) à Academia';
    }

    protected function getView(): string
    {
        return 'emails.notifications.trainee-registered';
    }

    protected function getTypeKey(): string
    {
        return 'trainee_registered';
    }
}
