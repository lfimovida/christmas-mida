<?php

namespace App\Notifications;

class NewUserRegisteredNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Novo Utilizador Registado';
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-user-registered';
    }

    protected function getTypeKey(): string
    {
        return 'new_user_registered';
    }
}





