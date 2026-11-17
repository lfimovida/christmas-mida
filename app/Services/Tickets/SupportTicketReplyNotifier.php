<?php

namespace App\Services\Tickets;

use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\Log;

final class SupportTicketReplyNotifier
{
    public static function notifyAuthor(
        SupportTicket $ticket,
        string $event,
        ?User $sender = null,
        bool $email = true,
        ?string $key = null,
    ): void {
        $author = User::find($ticket->user_id);
        if (! $author || ($sender && (int) $author->id === (int) $sender->id)) {
            return;
        }

        $notification = SupportTicketSiteAlertNotification::for($event, $ticket, $key === null ? null : $key.':'.$author->id);
        if ($key !== null && $author->notifications()->whereKey($notification->id)->exists()) {
            return;
        }

        try {
            $author->notify($notification);
        } catch (\Throwable $e) {
            Log::warning('Ticket author notification failed', [
                'class' => self::class,
                'ticket_id' => $ticket->id,
            ]);

            throw $e;
        }

        if (! $email) {
            return;
        }

        try {
            EmailNotificationService::send('support_ticket_updated', [
                'reference' => $ticket->reference(),
                'status_label' => $ticket->statusLabel(),
                'has_reply' => $event === SupportTicketSiteAlertNotification::REPLY,
                'url' => route('tickets.show', $ticket->id),
            ], $ticket, null, $sender?->id);
        } catch (\Throwable $e) {
            Log::warning('Ticket update email failed', [
                'class' => self::class,
                'ticket_id' => $ticket->id,
            ]);
        }
    }

    public static function notifySupport(SupportTicket $ticket, ?string $key = null): void
    {
        $recipient = $ticket->assigned_to
            ? User::whereKey($ticket->assigned_to)->whereHas('roles', fn ($q) => $q->whereIn('name', SupportTicket::MANAGER_ROLES))->first()
            : null;
        $recipients = $recipient ? collect([$recipient]) : User::role(SupportTicket::MANAGER_ROLES)->get();

        foreach ($recipients as $recipient) {
            $notification = SupportTicketSiteAlertNotification::for(
                SupportTicketSiteAlertNotification::ESCALATED,
                $ticket,
                $key === null ? null : $key.':'.$recipient->id,
            );
            if ($key !== null && $recipient->notifications()->whereKey($notification->id)->exists()) {
                continue;
            }
            try {
                $recipient->notify($notification);
            } catch (\Throwable $e) {
                Log::warning('Ticket support notification failed', [
                    'class' => self::class,
                    'ticket_id' => $ticket->id,
                ]);
                throw $e;
            }
        }
    }
}
