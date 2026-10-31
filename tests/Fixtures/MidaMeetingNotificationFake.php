<?php

namespace Tests\Fixtures;

use App\Notifications\MidaMeetingInformationNotification;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/** Installed Laravel has no selective Notification::fake/except support. */
final class MidaMeetingNotificationFake extends NotificationFake
{
    public static function install(): self
    {
        $fake = new self;
        Notification::swap($fake);

        return $fake;
    }

    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        if ($notification instanceof MidaMeetingInformationNotification) {
            return (new ChannelManager(app()))->sendNow($notifiables, $notification, ['database']);
        }

        return parent::sendNow($notifiables, $notification, $channels);
    }
}
