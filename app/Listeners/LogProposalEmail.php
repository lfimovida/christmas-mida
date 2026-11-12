<?php

namespace App\Listeners;

use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;

/**
 * Writes one proposal_email_logs row for every mail-channel notification tied
 * to a Proposal. Because every notification in the app goes through
 * BaseNotification (which carries the related model), this single hook covers
 * the whole credit-process email surface — requests, reminders, rejections,
 * approvals and internal staff notices — without touching each send site.
 *
 * Best effort: a logging failure must never break the send that triggered it.
 */
class LogProposalEmail
{
    /**
     * Keys copied from the notification payload into the log's context column.
     * Kept to non-PII scheduling metadata (the recipient fields already state
     * who got the email).
     */
    private const CONTEXT_KEYS = [
        'reminder_day',
        'days_left',
        'reminder_window',
        'deadline_date',
        'consent_id',
        'is_final_day',
        // Whether the process was on the automatic-cancellation track when the
        // reminder went out — the one thing that decides if the email quoted a
        // deadline at all, so the registry can answer "why was this client
        // warned and that one not".
        'can_expire',
        // Set when a person pressed the button instead of the daily cron, so
        // the process's email registry can tell the two apart.
        'is_manual',
        // Set while a devolution is open: the reminder repeated the corrections
        // instead of asking for a first submission. Kept so the registry can
        // explain, months later, why that email read differently.
        'is_returned',
        // LF-100483: the stage a stage email was sent for — the client stage
        // emails are sent once per (type, stage), and funding_cancelled_client
        // serves Cancelado, Descontinuado and Recusado RGPD.
        'new_stage',
        // LF-1647: motivo (enum) dos avisos RGPD recusado/expirado/retirado;
        // sem dados pessoais. Serve o título «retirado» no histórico.
        'reason',
    ];

    public function handle(NotificationSent $event): void
    {
        try {
            if ($event->channel !== 'mail') {
                return;
            }

            $notification = $event->notification;
            if (!$notification instanceof BaseNotification) {
                return;
            }

            $proposal = $notification->logRelatedModel();
            if (!$proposal instanceof Proposal) {
                return;
            }

            [$email, $name] = $this->resolveRecipient($event->notifiable);
            if (!$email) {
                return;
            }

            $data = $notification->logData();

            $context = array_filter(
                array_intersect_key($data, array_flip(self::CONTEXT_KEYS)),
                fn ($v) => $v !== null
            );

            // `reason` só dos avisos RGPD e só se for um código (nunca texto livre).
            if (isset($context['reason'])
                && (! str_starts_with((string) $notification->logTypeKey(), 'rgpd_consent_')
                    || ! is_string($context['reason'])
                    || preg_match('/^[a-z_]{1,64}$/', $context['reason']) !== 1)) {
                unset($context['reason']);
            }

            ProposalEmailLog::create([
                'proposal_id'     => $proposal->id,
                'email_type_key'  => $notification->logTypeKey(),
                'recipient_email' => $email,
                'recipient_name'  => $name,
                'subject'         => $notification->logSubject(),
                'context'         => $context ?: null,
                'dedupe_key'      => $data['_dedupe_key'] ?? null,
                'sent_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write proposal email log', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{0: ?string, 1: ?string} [email, name]
     */
    private function resolveRecipient($notifiable): array
    {
        if ($notifiable instanceof \App\Models\User) {
            return [$notifiable->email, $notifiable->name];
        }

        if ($notifiable instanceof AnonymousNotifiable) {
            $route = $notifiable->routes['mail'] ?? null;
            if (is_string($route)) {
                return [$route, null];
            }
            if (is_array($route)) {
                // ['email' => 'Display Name'] or ['email']
                $email = array_key_first($route);
                if (is_int($email)) {
                    return [$route[$email] ?? null, null];
                }
                return [$email, is_string($route[$email]) ? $route[$email] : null];
            }
        }

        return [null, null];
    }
}
