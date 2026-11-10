<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class CustomResetPasswordNotification extends Notification
{
    public $token;

    public function __construct($token)
    {
        $this->token = $token;
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        // LF-100648 — a origem vem do APP_URL, nunca do Host do pedido
        // (um Host forjado levaria o token para outro domínio).
        $url = rtrim(config('app.url'), '/').route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false);

        return (new MailMessage)
            ->subject('Redefinir a sua palavra-passe')
            ->view('emails.password-reset', [
                'url' => $url,
                'user' => $notifiable,
            ]);
    }
}
