<?php

namespace App\Notifications\Channels;

use App\Notifications\BaseNotification;
use App\Support\GcSenderFallback;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;

/**
 * O canal `mail` de sempre (registado no lugar do MailChannel do framework,
 * ver AppServiceProvider), com uma única diferença: uma notificação de cliente
 * do crédito que sai em nome da GC e cujo endereço o relay recusa como
 * remetente é reenviada UMA vez do endereço dos financiamentos
 * (GcSenderFallback). As restantes notificações passam sem alteração.
 */
class GcFallbackMailChannel extends MailChannel
{
    public function send($notifiable, Notification $notification)
    {
        $gcSender = $notification instanceof BaseNotification ? $notification->gcSender() : null;

        if (!$gcSender) {
            return parent::send($notifiable, $notification);
        }

        $result = null;
        GcSenderFallback::send(
            $gcSender,
            function (array $sender) use ($notifiable, $notification, &$result) {
                $notification->sendAs($sender);
                try {
                    $result = parent::send($notifiable, $notification);
                } finally {
                    $notification->sendAs(null);
                }
            },
            $notification->senderLogContext(),
        );

        return $result;
    }
}
