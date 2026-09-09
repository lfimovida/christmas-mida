<?php

namespace App\Notifications;

class RealEstateOwnerReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Lembrete: o teu processo de imobiliário aguarda a tua ação — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-owner-reminder';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_owner_reminder';
    }
}
