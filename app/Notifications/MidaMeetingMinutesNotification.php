<?php

namespace App\Notifications;

/**
 * LF-100512 — o aviso de que a ata de uma reunião da Mida está pronta (só o
 * título e o link, nunca o texto), a quem a enviou à reunião (Definições de Email → «Mida — Ata da Reunião»). Só o canal de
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
        return 'A ata da reunião «' . ($this->data['title'] ?? 'Reunião') . '» está disponível';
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
