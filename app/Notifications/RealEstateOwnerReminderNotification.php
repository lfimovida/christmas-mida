<?php

namespace App\Notifications;

class RealEstateOwnerReminderNotification extends BaseNotification
{
    /** Público: o histórico de lembretes regista exactamente o assunto que saiu. */
    public const SUBJECT = 'Lembrete: o teu processo de imobiliário aguarda a tua ação — Grupo L&F';

    protected function getSubject(): string
    {
        return self::SUBJECT;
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
