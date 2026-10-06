<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Notifications\BaseNotification;
use App\Services\OneSignalPushService;
use App\Support\ReleaseClientEarly;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * LF-1468 — o canal `push` (OneSignal). O BaseNotification::via() só o junta
 * quando o tipo tem push ligado e o OneSignalPushService está pronto; aqui
 * repete-se a verificação do ambiente porque, numa fila, o job pode correr
 * noutro processo (e o shouldSend() da retirada RGPD já correu antes).
 *
 * Nunca lança: uma falha do OneSignal não pode travar o email nem o sininho.
 * Claim idempotente por notificação + utilizador: um retry do job não manda
 * o mesmo push duas vezes.
 */
class OneSignalChannel
{
    public function __construct(private OneSignalPushService $push)
    {
    }

    public function send($notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! $notification instanceof BaseNotification) {
            return;
        }

        if (! OneSignalPushService::ready()) {
            return;
        }

        $context = [
            'type' => $notification->logTypeKey(),
            'notification_id' => $notification->id,
            'user_id' => $notifiable->getKey(),
        ];

        try {
            if (! Cache::add('push:onesignal:' . $notification->id . ':' . $notifiable->getKey(), true, now()->addDay())) {
                return;
            }

            // Depois da resposta: defer() corre no terminate() (também depois
            // de uma resposta de erro, always: true; e depois de cada job numa
            // fila assíncrona). Em produção (php:8.2-apache, mod_php) não há
            // fastcgi_finish_request e um defer() sozinho NÃO liberta o
            // browser: a resposta só fecha quando o script acaba. Por isso
            // ReleaseClientEarly torna a resposta deste pedido auto-delimitada
            // (Content-Length, Connection: close, sem gzip) para o cliente a dar
            // por completa antes de os envios começarem. Se isso falhar (p.ex.
            // uma resposta em stream), o custo fica limitado pelos timeouts
            // curtos e pelo disjuntor do OneSignalPushService.
            ReleaseClientEarly::releaseThisResponse();
            defer(function () use ($notifiable, $notification, $context) {
                try {
                    $message = $notification->toPush($notifiable);

                    $this->push->send(
                        (int) $notifiable->getKey(),
                        $message['title'],
                        $message['body'],
                        OneSignalPushService::bellLink($notification->id),
                        $context,
                    );
                } catch (\Throwable $e) {
                    Log::warning('Push (OneSignal) não enviado: erro a preparar a mensagem.', $context + [
                        'error' => get_class($e),
                    ]);
                }
            }, always: true);
        } catch (\Throwable $e) {
            Log::warning('Push (OneSignal) não enviado: erro a preparar a mensagem.', $context + [
                'error' => get_class($e),
            ]);
        }
    }
}
