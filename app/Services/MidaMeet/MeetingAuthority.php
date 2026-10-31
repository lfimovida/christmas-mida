<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * André 29/10: a autoridade para a Mida entrar numa reunião e captar é a
 * declaração do ORGANIZADOR na criação da reunião — confirma que informou
 * todos os participantes de que a Mida vai participar, gravar e transcrever,
 * e assume a responsabilidade por esse aviso. A verificação participante a
 * participante (identidades, admissões) fica para um card próprio, de baixa
 * prioridade: esta autoridade não a substitui nem a finge
 * (`admissionsControlled` é sempre false na prova).
 *
 * O worker pergunta aqui (POST /api/mida-meet/{uuid}/authority) antes de
 * entrar (join), enquanto espera na sala (awaiting), antes de começar a
 * gravar (capture) e periodicamente durante e depois da captação (lease).
 * Cada resposta positiva vale TTL_SECONDS: sem renovação a captação pára.
 */
final class MeetingAuthority
{
    public const VERSION = 'mida-organizer-authority-v1';

    public const TEXT = 'Confirmo que informei todos os participantes de que a Mida vai participar nesta reunião, gravar e transcrever, e assumo a responsabilidade por esse aviso.';

    public const POLICY_VERSION = 'lf-organizer-attestation-v1';

    public const PROCEDURE = 'organiser-notice-v1';

    public const OPERATIONS = ['join', 'awaiting', 'capture', 'lease'];

    /** Validade de cada resposta positiva: o worker renova (lease) antes de acabar. */
    public const TTL_SECONDS = 300;

    /** A Mida só entra até 2 h depois da declaração (o formulário envia-a já). */
    public const JOIN_WINDOW_MINUTES = 120;

    /** Nenhuma reunião capta mais de 8 h depois da declaração. */
    public const SESSION_HOURS = 8;

    public static function record(MidaMeeting $meeting, User $organizer): void
    {
        $meeting->forceFill([
            'organizer_authority_by' => $organizer->id,
            'organizer_authority_at' => now(),
            'organizer_authority_version' => self::VERSION,
            'organizer_authority_revoked_at' => null,
        ]);
    }

    /** A Mida foi tirada da reunião: deixa de haver autoridade para entrar ou captar ao vivo. */
    public static function revoke(MidaMeeting $meeting): void
    {
        if ($meeting->organizer_authority_revoked_at === null) {
            $meeting->forceFill(['organizer_authority_revoked_at' => now()])->save();
        }
    }

    public static function present(MidaMeeting $meeting): bool
    {
        return $meeting->organizer_authority_by !== null && $meeting->organizer_authority_at !== null
            && (int) $meeting->organizer_authority_by === (int) $meeting->requested_by
            && $meeting->organizer_authority_version === self::VERSION;
    }

    /**
     * @param  array{operation: string, generation: mixed, bot_id: mixed, phase?: mixed}  $ctx
     * @return array{ok: bool, reason: string, proof?: array<string, mixed>}
     */
    public static function verify(MidaMeeting $meeting, array $ctx, ?Carbon $now = null): array
    {
        $now ??= now();
        $deny = fn (string $reason) => ['ok' => false, 'reason' => $reason];
        $operation = $ctx['operation'] ?? null;
        $botId = is_string($ctx['bot_id'] ?? null) && $ctx['bot_id'] !== '' ? $ctx['bot_id'] : null;
        $phase = ($ctx['phase'] ?? 'live') === 'post' ? 'post' : 'live';

        if (! in_array($operation, self::OPERATIONS, true)) {
            return $deny('invalid_operation');
        }
        if (! self::present($meeting)) {
            return $deny('organizer_authority_missing');
        }
        if (! is_string($meeting->generation) || ! is_string($ctx['generation'] ?? null) || ! hash_equals($meeting->generation, $ctx['generation'])) {
            return $deny('generation_mismatch');
        }
        if ($meeting->data_purged_at || $meeting->worker_released_at) {
            return $deny('meeting_gone');
        }
        $at = $meeting->organizer_authority_at;
        if ($at->gt($now) || $now->gt($at->copy()->addHours(self::SESSION_HOURS))) {
            return $deny('outside_window');
        }

        // Bot binding: once the platform recorded the bot, only that bot.
        $recorded = is_string($meeting->bot_id) && $meeting->bot_id !== '' ? $meeting->bot_id : null;
        if ($recorded !== null && ($botId === null || ! hash_equals($recorded, $botId))) {
            return $deny('bot_mismatch');
        }

        $live = $operation !== 'lease' || $phase === 'live';
        if ($live && $meeting->organizer_authority_revoked_at !== null) {
            return $deny('authority_revoked');
        }

        $allowed = match ($operation) {
            'join' => [MidaMeeting::STATUS_SCHEDULED, MidaMeeting::STATUS_JOINING],
            'awaiting' => [MidaMeeting::STATUS_SCHEDULED, MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE],
            'capture' => [MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE],
            // Depois da reunião (phase=post) a autoridade só cobre a ata do que já foi captado.
            'lease' => $live ? [MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE]
                : [MidaMeeting::STATUS_JOINING, MidaMeeting::STATUS_LIVE, MidaMeeting::STATUS_ENDED],
        };
        if (! in_array($meeting->status, $allowed, true)) {
            return $deny('meeting_not_active');
        }
        if ($operation === 'join' && $now->gt($at->copy()->addMinutes(self::JOIN_WINDOW_MINUTES))) {
            return $deny('join_window_expired');
        }
        if (in_array($operation, ['awaiting', 'capture', 'lease'], true) && $botId === null) {
            return $deny('bot_required');
        }
        if (in_array($operation, ['capture', 'lease'], true) && $recorded === null) {
            return $deny('bot_not_recorded');
        }
        // The worker starts capture by itself once Mida is in the call (30/10), so the
        // check the «Pedir verificação» button made (WorkerClient) is made here too.
        if ($operation === 'capture' && ! MeetingInformation::ready($meeting)) {
            return $deny('information_not_ready');
        }

        $expires = $now->copy()->addSeconds(self::TTL_SECONDS)->min($at->copy()->addHours(self::SESSION_HOURS));
        $evidence = self::evidenceHash($meeting);

        return ['ok' => true, 'reason' => 'verified', 'proof' => [
            'verified' => true,
            'operation' => $operation,
            'uuid' => $meeting->uuid,
            'generation' => $meeting->generation,
            'botId' => $botId,
            'expiresAt' => $expires->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'evidenceHash' => $evidence,
            'authorityId' => 'lf-platform-organizer',
            'policyVersion' => self::POLICY_VERSION,
            'noticeVersion' => self::VERSION,
            // Sem lista de participantes: a declaração do organizador cobre a sala.
            'participantIds' => [],
            'zoomConfUserIds' => [],
            'admissionsControlled' => false,
            'postProcessingAllowed' => true,
            'organiserAttestation' => [
                'procedure' => self::PROCEDURE,
                'attestedAt' => $at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'evidenceHash' => $evidence,
            ],
        ]];
    }

    /** O que o organizador confirmou, nesta geração: muda se mudar o texto, o organizador ou a hora. */
    public static function evidenceHash(MidaMeeting $meeting): string
    {
        return hash('sha256', json_encode([
            'schema' => self::POLICY_VERSION,
            'uuid' => $meeting->uuid,
            'generation' => $meeting->generation,
            'organizer_id' => (int) $meeting->organizer_authority_by,
            'at' => $meeting->organizer_authority_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'version' => $meeting->organizer_authority_version,
            'text_sha256' => hash('sha256', self::TEXT),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
