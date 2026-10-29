<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Database-only notice that the organiser declared the MIDA meeting policy. */
final class MidaMeetingInformationNotification extends Notification
{
    public function __construct(private readonly array $data) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toDatabase($notifiable): array
    {
        return $this->data;
    }
}
