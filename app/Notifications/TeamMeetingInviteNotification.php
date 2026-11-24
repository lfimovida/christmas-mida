<?php

namespace App\Notifications;

/**
 * LF-1772 (fatia 2) — convite ao cliente para uma reunião marcada nas
 * Comunicações de uma apólice ou de um processo de imobiliário. Sai só por
 * EmailNotificationService::send('team_meeting_invite'), com o interruptor de
 * Admin → Definições de Email.
 */
class TeamMeetingInviteNotification extends BaseNotification
{
    public const SUBJECT = 'Convite para reunião — Grupo L&F';

    protected function getSubject(): string
    {
        return self::SUBJECT;
    }

    protected function getView(): string
    {
        return 'emails.notifications.team-meeting-invite';
    }

    protected function getTypeKey(): string
    {
        return 'team_meeting_invite';
    }
}
