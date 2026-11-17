<?php

namespace App\Services;

use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WhatsappClientRepliedNotification;
use App\Support\ProcessManagementAccess;
use App\Support\WhatsAppUnmatchedAccess;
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

    /** LF-100656: `data.type` do aviso de mensagem num processo recusado por RGPD (só sino). */
    public const RGPD_REFUSED_KEY = 'whatsapp_rgpd_refused_inbound';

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
        // LF-100656: o webhook já não guarda mensagens nesse processo; o aviso
        // sem texto é o alertRgpdRefused().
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
                self::writeBell($user, (new WhatsappClientRepliedNotification($data, $proposal))->toArray($user));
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

    /**
     * LF-100656 — o cliente escreveu por WhatsApp num processo «Recusado RGPD»
     * (ou com o consentimento retirado). A mensagem não ficou no processo: está
     * em «WhatsApp por associar». Avisa no sino, sem o texto:
     *  - a gestora atribuída ao processo (credit_manager_id), quando o tipo tem
     *    «Gestora de Crédito atribuída» ligado — mesmo que não abra a fila (CreditTeamManager): então o sino não aponta para
     *    a fila e diz só que a resposta ficou retida;
     *  - quem a regra do tipo `whatsapp_client_replied` avisaria e pode abrir
     *    a fila (o consultor não a abre e o aviso não lhe serviria).
     *
     * Governado pelo mesmo interruptor em Definições de Email. Sem email: o
     * email deste tipo leva o texto do cliente, e um processo recusado não o
     * deve espalhar.
     */
    public static function alertRgpdRefused(int $proposalId): void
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

        $users = [];
        // Só com «Gestora de Crédito atribuída» ligado neste tipo, como no
        // alerta normal (EmailNotificationService::getRecipients).
        $assigned = $setting->include_credit_manager && $proposal->credit_manager_id
            ? User::find($proposal->credit_manager_id)
            : null;
        if ($assigned) {
            $users[$assigned->id] = $assigned;
        }
        foreach (array_merge(EmailNotificationService::getRecipients($setting, $proposal), [$proposal->responsibleConsultant()]) as $recipient) {
            if (is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                $recipient = User::where('email', $recipient)->first();
            }
            if ($recipient instanceof User && WhatsAppUnmatchedAccess::allows($recipient)) {
                $users[$recipient->id] = $recipient;
            }
        }

        if (!$users) {
            Log::warning('Inbound WhatsApp on an RGPD-refused process has nobody to alert', ['proposal_id' => $proposalId]);

            return;
        }

        $ref = $proposal->number ?: ('GC ' . $proposal->id);
        $payload = [
            'type'  => self::RGPD_REFUSED_KEY,
            'title' => "Mensagem de WhatsApp num processo recusado (RGPD) — processo nº {$ref}",
            'data'  => [
                'proposal_id'     => $proposal->id,
                'proposal_number' => $ref,
                'count'           => 1,
            ],
            'related_model_type' => Proposal::class,
            'related_model_id'   => $proposal->id,
        ];

        foreach ($users as $user) {
            try {
                // Só aponta para a fila quem a pode abrir.
                $payload['data']['queue'] = WhatsAppUnmatchedAccess::allows($user);
                self::writeBell($user, $payload);
            } catch (\Throwable $e) {
                Log::warning('Failed to write the WhatsApp RGPD-refused bell entry: ' . $e->getMessage(), [
                    'proposal_id' => $proposalId, 'user_id' => $user->id,
                ]);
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
    private static function writeBell(User $user, array $payload): void
    {
        $proposalId = $payload['data']['proposal_id'];

        DB::transaction(function () use ($user, $payload, $proposalId) {
            $existing = DatabaseNotification::query()
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $user->id)
                ->where('type', WhatsappClientRepliedNotification::class)
                // LF-100656: o aviso de processo recusado não se junta à
                // entrada de uma mensagem normal (nem o contrário).
                ->where('data->type', $payload['type'])
                ->whereNull('read_at')
                ->where('data->data->proposal_id', $proposalId)
                ->where('created_at', '>=', now()->subMinutes(self::BELL_WINDOW_MINUTES))
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $data = $existing->data;
                $data['data']['count'] = (int) ($data['data']['count'] ?? 1) + 1;
                // The RGPD-refused bell has no reply window (nobody answers on
                // that process): reading the key there threw and the second
                // message never bumped the entry.
                if (array_key_exists('reply_until', $payload['data'])) {
                    $data['data']['reply_until'] = $payload['data']['reply_until'];
                }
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
