<?php

namespace App\Notifications;

/**
 * A caixa de email que a gestora ligou deixou de aceitar a palavra-passe
 * (LF-100372). A leitura parou; volta quando ela a voltar a ligar.
 *
 * O nome da classe é o StudlyCase da key (mailbox_connection_failed), como o
 * EmailNotificationService a resolveria. BaseNotification::via() dá email +
 * sininho a um User. Não está ligada a um processo: nada de cliente aqui.
 */
class MailboxConnectionFailedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'A tua caixa de email deixou de estar ligada à plataforma';
    }

    protected function getView(): string
    {
        return 'emails.notifications.mailbox-connection-failed';
    }

    protected function getTypeKey(): string
    {
        return 'mailbox_connection_failed';
    }
}
