<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Models\User;
use App\Notifications\MidaMeetingInformationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Information facts only. A declaration never supplies legal capture authority. */
final class MeetingInformation
{
    public const VERSION = 'mida-meeting-information-v1';

    public const TEXT = 'Confirmo que informei previamente todos os participantes da presença da MIDA, da captação e processamento de áudio e da finalidade de produzir uma transcrição e uma ata, de acordo com a política de privacidade da LF Seguros.';

    public const NOTICE = 'A reunião para a qual foste convidado contará com a presença da MIDA. O áudio será processado para criar uma transcrição e uma ata. Os resultados terão acessos restritos. Consulta as informações de privacidade antes de participares.';

    public static function normalizeEmails(array $emails): array
    {
        $out = [];
        foreach ($emails as $email) {
            if (! is_string($email) || ! filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Endereço de convidado inválido.');
            }
            $out[] = strtolower(trim($email));
        }
        $out = array_values(array_unique($out));
        if (count($out) > 51) {
            throw new InvalidArgumentException('Demasiados convidados.');
        }

        return $out;
    }

    public static function prepare(MidaMeeting $meeting, User $organizer, array $emails, bool $confirmed): array
    {
        if (! $confirmed || (int) $meeting->requested_by !== (int) $organizer->id || $meeting->data_purged_at) {
            throw new InvalidArgumentException('Declaração do organizador não verificada.');
        }
        $emails = self::normalizeEmails([...$emails, $organizer->email]);
        sort($emails);

        return MeetingLock::run($meeting->id, function () use ($meeting, $organizer, $emails): array {
            $event = self::event($meeting);
            $audit = $event ? json_decode($event->text, true) : null;
            if ($event && (! self::validDeclaration($meeting, $audit) || array_column($audit['recipients'] ?? [], 'email') !== $emails)) {
                throw new InvalidArgumentException('A declaração desta geração não pode ser substituída.');
            }
            if (! $event) {
                if ($meeting->bot_id || $meeting->started_at) {
                    throw new InvalidArgumentException('A informação tem de preceder a entrada da MIDA.');
                }
                $users = User::query()->whereIn(DB::raw('LOWER(email)'), $emails)->get()->keyBy(fn ($user) => strtolower($user->email));
                $audit = ['type' => 'meeting_information', 'generation' => $meeting->generation, 'meeting_uuid' => $meeting->uuid,
                    'organizer_id' => (int) $organizer->id, 'version' => self::VERSION, 'text' => self::TEXT,
                    'confirmed_at' => now('UTC')->toISOString(), 'recipients' => array_map(fn ($email) => [
                        'email' => $email, 'user_id' => $users->get($email)?->id,
                        'notification_id' => $users->has($email) ? (string) Str::uuid() : null,
                        'status' => $users->has($email) ? 'pending' : 'external_notice_pending', 'sent_at' => null,
                    ], $emails)];
                // Reserve IDs durably before delivery; MyISAM needs this mutex, not a transaction.
                $event = $meeting->events()->create(['at' => now(), 'kind' => 'state', 'seq' => null, 'text' => self::encode($audit)]);
            }
            foreach ($audit['recipients'] as &$recipient) {
                if ($recipient['user_id'] === null) {
                    continue;
                }
                $user = User::find($recipient['user_id']);
                try {
                    if (! $user || strtolower($user->email) !== $recipient['email']) {
                        throw new \RuntimeException('Recipient unavailable');
                    }
                    if (! self::delivered($user, $recipient, $meeting)) {
                        $notification = new MidaMeetingInformationNotification([
                            'type' => 'mida_meeting_information', 'title' => 'Informação sobre reunião com a MIDA',
                            'message' => self::NOTICE, 'url' => route('privacy-policy'),
                            'meeting_uuid' => $meeting->uuid, 'generation' => $meeting->generation, 'notice_version' => self::VERSION,
                        ]);
                        $notification->id = $recipient['notification_id'];
                        $user->notifyNow($notification, ['database']);
                    }
                    $delivery = self::delivered($user, $recipient, $meeting);
                    if (! $delivery) {
                        throw new \RuntimeException('Notification not recorded');
                    }
                    $recipient['status'] = 'sent';
                    $recipient['sent_at'] = $delivery->created_at->toISOString();
                } catch (\Throwable) {
                    $recipient['status'] = 'failed';
                    $recipient['sent_at'] = null;
                }
                $event->forceFill(['text' => self::encode($audit)])->save();
            }
            unset($recipient);

            return self::summary($meeting);
        });
    }

    private static function encode(array $audit): string
    {
        return json_encode($audit, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function event(MidaMeeting $meeting): ?MidaMeetingEvent
    {
        return $meeting->events()->where('kind', 'state')->whereNull('seq')
            ->where('text', 'like', '{"type":"meeting_information","generation":"'.$meeting->generation.'",%')->latest('id')->first();
    }

    private static function validDeclaration(MidaMeeting $meeting, mixed $audit): bool
    {
        return is_array($audit) && ($audit['type'] ?? null) === 'meeting_information'
            && ($audit['generation'] ?? null) === $meeting->generation
            && ($audit['meeting_uuid'] ?? null) === $meeting->uuid && ($audit['organizer_id'] ?? null) === (int) $meeting->requested_by
            && ($audit['version'] ?? null) === self::VERSION && ($audit['text'] ?? null) === self::TEXT
            && is_string($audit['confirmed_at'] ?? null) && strtotime($audit['confirmed_at']) !== false
            && strtotime($audit['confirmed_at']) <= now('UTC')->timestamp && ! $meeting->data_purged_at
            && (! $meeting->started_at || strtotime($audit['confirmed_at']) <= $meeting->started_at->timestamp);
    }

    private static function delivered(User $user, array $recipient, MidaMeeting $meeting): ?\Illuminate\Notifications\DatabaseNotification
    {
        $delivery = $user->notifications()->find($recipient['notification_id']);
        $data = $delivery?->data;

        return $delivery && $delivery->type === MidaMeetingInformationNotification::class
            && ($data['meeting_uuid'] ?? null) === $meeting->uuid && ($data['generation'] ?? null) === $meeting->generation
            && ($data['notice_version'] ?? null) === self::VERSION && ($data['message'] ?? null) === self::NOTICE ? $delivery : null;
    }

    public static function ready(MidaMeeting $meeting): bool
    {
        $event = self::event($meeting);
        $audit = $event ? json_decode($event->text, true) : null;
        if (! self::validDeclaration($meeting, $audit) || empty($audit['recipients']) || ! is_array($audit['recipients'])) {
            return false;
        }
        $includesOrganizer = false;
        foreach ($audit['recipients'] as $recipient) {
            // André 29/10: a guest outside the platform cannot get the in-app notice;
            // the organiser's declaration (MeetingAuthority) covers them instead.
            if (is_array($recipient) && ($recipient['user_id'] ?? null) === null
                && ($recipient['status'] ?? null) === 'external_notice_pending' && MeetingAuthority::present($meeting)) {
                continue;
            }
            if (! is_array($recipient) || ($recipient['status'] ?? null) !== 'sent' || empty($recipient['sent_at'])
                || ! Str::isUuid($recipient['notification_id'] ?? '')) {
                return false;
            }
            $sentAt = is_string($recipient['sent_at']) ? strtotime($recipient['sent_at']) : false;
            if ($sentAt === false || $sentAt > now('UTC')->timestamp || ($meeting->started_at && $sentAt > $meeting->started_at->timestamp)) {
                return false;
            }
            $user = User::find($recipient['user_id'] ?? null);
            if (! $user || strtolower($user->email) !== ($recipient['email'] ?? null) || ! self::delivered($user, $recipient, $meeting)) {
                return false;
            }
            $includesOrganizer = $includesOrganizer || (int) $user->id === (int) $meeting->requested_by;
        }

        return $includesOrganizer;
    }

    public static function summary(MidaMeeting $meeting): array
    {
        $event = self::event($meeting);
        $audit = $event ? json_decode($event->text, true) : [];
        $recipients = is_array($audit['recipients'] ?? null) ? $audit['recipients'] : [];
        $external = array_values(array_column(array_filter($recipients, fn ($r) => ($r['user_id'] ?? null) === null), 'email'));

        return ['ready' => self::ready($meeting), 'version' => $audit['version'] ?? null,
            'confirmed_at' => $audit['confirmed_at'] ?? null, 'organizer_id' => $audit['organizer_id'] ?? null,
            'internal_count' => count($recipients) - count($external),
            'sent_count' => count(array_filter($recipients, fn ($r) => ($r['status'] ?? null) === 'sent')),
            'external' => $external, 'external_notice' => self::NOTICE.' '.route('privacy-policy'),
            'capture_authorized' => false];
    }

    public static function assertReady(MidaMeeting $meeting): void
    {
        if (! self::ready($meeting)) {
            throw new WorkerUnavailable('Informação prévia ou avisos dos convidados não verificados.', 423);
        }
    }
}
