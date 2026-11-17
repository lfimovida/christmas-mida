<?php

namespace App\Notifications;

/**
 * LF-100454 — chegou email novo à caixa que a gestora ligou à plataforma.
 *
 * O sino é escrito à parte, agrupado por remetente e assunto
 * (App\Services\ProcessEmail\MailboxNewEmailAlert::writeBell), por isso esta
 * notificação NUNCA usa o canal `database`: só o email (se o tipo o tiver
 * ligado em Definições de Email — desligado por omissão) e o push (idem).
 *
 * Nunca leva o corpo de nenhum email: o email do aviso diz quantos chegaram e
 * de quem/com que assunto (dados da caixa dela); o push nem isso — o ecrã de
 * bloqueio do telemóvel mostra-o a quem estiver ao lado.
 */
class MailboxNewEmailNotification extends BaseNotification
{
    public bool $withMail = false;

    public function via($notifiable): array
    {
        $channels = array_values(array_diff(parent::via($notifiable), ['database']));
        if (! $this->withMail) {
            $channels = array_values(array_diff($channels, ['mail']));
        }

        return $channels;
    }

    public function toPush($notifiable): array
    {
        $count = (int) ($this->data['count'] ?? 1);

        return [
            'title' => 'Email novo',
            'body'  => $count > 1 ? "{$count} emails novos na tua caixa." : 'Tens um email novo na tua caixa.',
        ];
    }

    protected function getSubject(): string
    {
        $count = (int) ($this->data['count'] ?? 1);

        return $count > 1 ? "{$count} emails novos na tua caixa" : 'Email novo na tua caixa';
    }

    protected function getView(): string
    {
        return 'emails.notifications.mailbox-new-email';
    }

    protected function getTypeKey(): string
    {
        return 'mailbox_new_email';
    }
}
