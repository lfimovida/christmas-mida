<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class SetPasswordNotification extends Notification
{
    public $token;
    public $isAcademy;

    public function __construct($token, $isAcademy = false)
    {
        $this->token = $token;
        $this->isAcademy = $isAcademy;
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        $url = url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));

        $template = $this->isAcademy 
            ? 'emails.notifications.set-password-academy' 
            : 'emails.notifications.set-password';

        return (new MailMessage)
            ->subject('Bem-vindo! Defina a sua Password')
            ->view($template, [
                'url' => $url,
                'user' => $notifiable,
            ]);
    }
}

