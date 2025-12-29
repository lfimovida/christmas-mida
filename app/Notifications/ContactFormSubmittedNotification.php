<?php

namespace App\Notifications;

class ContactFormSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova Mensagem de Contacto - Sobre Nós';
    }

    protected function getView(): string
    {
        return 'emails.notifications.contact-form-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'contact_form_submitted';
    }
}





