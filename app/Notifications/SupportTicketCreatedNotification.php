<?php

namespace App\Notifications;

/**
 * LF-100391 — email a quem gere os tickets quando alguém abre um. Só o canal
 * de email: o aviso no sino é o SupportTicketSiteAlertNotification, que sai
 * sempre, e isto não o pode duplicar.
 */
class SupportTicketCreatedNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return in_array('mail', parent::via($notifiable), true) ? ['mail'] : [];
    }

    protected function getSubject(): string
    {
        return 'Novo ticket ' . ($this->data['reference'] ?? '') . ' na plataforma';
    }

    protected function getView(): string
    {
        return 'emails.notifications.support-ticket-created';
    }

    protected function getTypeKey(): string
    {
        return 'support_ticket_created';
    }
}
