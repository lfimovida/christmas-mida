<?php

namespace App\Services;

use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WhatsappClientRepliedNotification;
use App\Support\ProcessManagementAccess;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-152 + LF-1462 — an inbound WhatsApp message (text or file) wakes up whoever
 * handles the process: a bell entry and, when the type has email on, an email.
 *
 * Governed by ONE row in Definições de Email (`whatsapp_client_replied`):
 *   - type off            → nothing at all, bell and email;
 *   - recipients          → the type's own configuration (roles, emails,
 *                           «Gestora de Crédito atribuída» = include_credit_manager,
 *                           …) plus the responsible consultant (assignee, else
 *                           creator), who has always been told;
 *   - `mail_enabled` off  → bell only.
 *
 * Every User recipient must be able to OPEN the process, by the very query the
 * process page uses (ProcessManagementAccess): a configured role must never turn
 * the client's text into mail for somebody who cannot see the process.
 *
 * The bell NEVER carries what the client wrote (text, caption, filename, name):
 * only the process number, the reply deadline and a counter. The email keeps its
 * text as it always had.
 *
 * Messages that arrive within BELL_WINDOW_MINUTES of the previous one, for the
 * same process and recipient, update that unread entry instead of adding one.
 */
class WhatsAppInboundAlertService
{
    public const TYPE_KEY = 'whatsapp_client_replied';

    /** Sliding window: measured from the last message folded into the entry. */
    public const BELL_WINDOW_MINUTES = 5;

    public static function alert(int $proposalId, ?string $clientName, string $body): void
    {
        $type = EmailNotificationType::where('key', self::TYPE_KEY)->where('is_active', true)->first();
        $setting = $type?->setting;
        if (!$setting || !$setting->is_enabled) {
            return;
        }

        $proposal = Proposal::find($proposalId);
        if (!$proposal) {
            return;
        }

        // A process whose consent was withdrawn is purged: nobody is told about
        // a message on it (same rule as BaseNotification::shouldSend()).
        if ($proposal->stage === 'Recusado RGPD') {
            return;
        }

        $recipients = array_merge(
            EmailNotificationService::getRecipients($setting, $proposal),
            [$proposal->responsibleConsultant()]
        );

        // Um endereço da lista «emails específicos» só vale se for de um
        // utilizador — e então passa pelo mesmo teste de acesso. Um endereço sem
        // utilizador não recebe o texto do cliente (decisão da revisão da PR 534).
        $recipients = array_map(function ($recipient) {
            if (is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                return User::where('email', $recipient)->first() ?? $recipient;
            }

            return $recipient;
        }, $recipients);

        $seen = [];
        $users = [];
        $dropped = 0;
        foreach ($recipients as $recipient) {
            if ($recipient instanceof User) {
                if (isset($seen['u' . $recipient->id])) {
                    continue;
                }
                $seen['u' . $recipient->id] = true;
                if (self::canOpenProcess($recipient, $proposal->id)) {
                    $users[] = $recipient;
                } else {
                    $dropped++;
                }
            } elseif (is_string($recipient)) {
                $dropped++;
            }
        }

        if ($dropped > 0) {
            // Sem dados do cliente: só o processo e quantos ficaram de fora.
            Log::info('Inbound WhatsApp alert: recipients without access to the process were dropped', [
                'proposal_id' => $proposalId, 'dropped' => $dropped,
            ]);
        }

        if (!$users) {
            Log::warning('Inbound WhatsApp has nobody to alert', ['proposal_id' => $proposalId]);

            return;
        }

        $data = [
            'proposal_id'     => $proposal->id,
            'proposal_number' => $proposal->number ?: ('GC ' . $proposal->id),
            'client_name'     => $clientName,
            'message'         => Str::limit($body, 300),
            // The absolute moment, not "24 hours": whoever reads this tomorrow
            // morning cannot convert a duration into anything useful. Same
            // format the process detail already uses.
            'reply_until'     => now()->addHours(24)->format('d-m-Y H:i'),
        ];

        $mail = (bool) ($setting->mail_enabled ?? true);

        foreach ($users as $user) {
            try {
                self::writeBell($user, new WhatsappClientRepliedNotification($data, $proposal));
            } catch (\Throwable $e) {
                Log::warning('Failed to write the WhatsApp bell entry: ' . $e->getMessage(), [
                    'proposal_id' => $proposalId, 'user_id' => $user->id,
                ]);
            }
            if ($mail) {
                try {
                    $user->notify(new WhatsappClientRepliedNotification($data, $proposal));
                } catch (\Throwable $e) {
                    Log::warning('Failed to email the WhatsApp alert: ' . $e->getMessage(), [
                        'proposal_id' => $proposalId, 'user_id' => $user->id,
                    ]);
                }
            }
        }
    }

    /** The process page's own door and scope (ProcessManagementController::userSeesProposal, for a given user). */
    public static function canOpenProcess(User $user, int $proposalId): bool
    {
        return ProcessManagementAccess::allows($user)
            && ProcessManagementAccess::proposalsQuery($user)->whereKey($proposalId)->exists();
    }

    /**
     * One unread entry per process and recipient inside the window; a new
     * message bumps its counter and its created_at (the bell orders by it), so it
     * climbs back to the top instead of sitting where the first message put it.
     */
    private static function writeBell(User $user, WhatsappClientRepliedNotification $notification): void
    {
        $payload = $notification->toArray($user);
        $proposalId = $payload['data']['proposal_id'];

        DB::transaction(function () use ($user, $payload, $proposalId) {
            $existing = DatabaseNotification::query()
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $user->id)
                ->where('type', WhatsappClientRepliedNotification::class)
                ->whereNull('read_at')
                ->where('data->data->proposal_id', $proposalId)
                ->where('created_at', '>=', now()->subMinutes(self::BELL_WINDOW_MINUTES))
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $data = $existing->data;
                $data['data']['count'] = (int) ($data['data']['count'] ?? 1) + 1;
                $data['data']['reply_until'] = $payload['data']['reply_until'];
                $existing->data = $data;
                $existing->created_at = now();
                $existing->save();

                return;
            }

            $user->notifications()->create([
                'id'   => (string) Str::uuid(),
                'type' => WhatsappClientRepliedNotification::class,
                'data' => $payload,
            ]);
        });
    }
}
