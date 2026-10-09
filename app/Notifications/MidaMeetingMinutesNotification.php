<?php

namespace App\Notifications;

/**
 * LF-100512 — a ata de uma reunião da Mida, por email, a quem a enviou à
 * reunião (Definições de Email → «Mida — Ata da Reunião»). Só o canal de
 * email: o painel já mostra a ata e o sino não acrescenta nada.
 */
class MidaMeetingMinutesNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return in_array('mail', parent::via($notifiable), true) ? ['mail'] : [];
    }

    protected function getSubject(): string
    {
        return 'Ata da reunião «' . ($this->data['title'] ?? 'Reunião') . '»';
    }

    protected function getView(): string
    {
        return 'emails.notifications.mida-meeting-minutes';
    }

    protected function getTypeKey(): string
    {
        return 'mida_meeting_minutes';
    }
}
