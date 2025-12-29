<?php

namespace App\Notifications;

class LeadWantsContactNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova Lead - Cliente Quer Ser Contactado';
    }

    protected function getView(): string
    {
        return 'emails.notifications.lead-wants-contact';
    }

    protected function getTypeKey(): string
    {
        return 'lead_wants_contact';
    }
}





