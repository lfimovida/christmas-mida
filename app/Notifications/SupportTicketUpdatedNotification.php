<?php

namespace App\Notifications;

/**
 * LF-100391 — email ao autor quando lhe respondem ou quando o estado do
 * ticket muda. Só o canal de email: o aviso no sino sai à parte, sempre.
 */
class SupportTicketUpdatedNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return in_array('mail', parent::via($notifiable), true) ? ['mail'] : [];
    }

    protected function getSubject(): string
    {
        return 'Atualização do seu ticket ' . ($this->data['reference'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.support-ticket-updated';
    }

    protected function getTypeKey(): string
    {
        return 'support_ticket_updated';
    }
}
