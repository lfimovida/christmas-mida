<?php

namespace App\Services\TeamWhatsApp;

use App\Models\MidaMeeting;
use App\Models\TeamMeeting;
use App\Models\TeamRecordingConsent;
use App\Models\User;
use App\Services\EmailNotificationService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-1772 (fatia 2) — o separador «Reunião» das Comunicações.
 *
 * Marcar: a reunião fica no registo; o convite segue por email (tipo
 * `team_meeting_invite`, Admin → Definições de Email) e por WhatsApp (fase 1
 * do LF-100389: grava-se como simulação, nada sai). Os dois levam a ligação.
 *
 * «A Mida entra e faz a ata»: a Mida só entra com o consentimento do cliente
 * para gravar, pedido UMA vez por registo (André, 15/11): se ainda não existe,
 * o convite leva a ligação para a página pública onde o cliente o dá ou recusa;
 * depois disso nenhum convite o volta a pedir. Retirar é na mesma página.
 * Quem marca confirma também a declaração do organizador da Mida Meet
 * (MeetingAuthority, André 29/10).
 *
 * Fatia 3 (com o Francisco): a Mida entra sozinha à hora marcada e a ata
 * aparece aqui. Nesta fatia a intenção e o consentimento ficam registados.
 */
final class TeamMeetings
{
    public const TYPE_KEY = 'team_meeting_invite';

    public const MAX_AHEAD_DAYS = 365;

    /**
     * The record's consent: the one on its own key, else one a policy of the
     * proposal got before it was linked (LF-100389 phase 2) — asked once.
     */
    public static function consentFor(Conversation $conversation): ?TeamRecordingConsent
    {
        foreach ($conversation->recordKeys() as [$type, $id]) {
            $consent = TeamRecordingConsent::where('subject_type', $type)->where('subject_id', $id)->first();
            if ($consent !== null) {
                return $consent;
            }
        }

        return null;
    }

    /** Meetings of the record (its own key and the linked policies' keys). */
    private static function ofRecord(Conversation $conversation)
    {
        return TeamMeeting::query()->where(function ($q) use ($conversation) {
            foreach ($conversation->recordKeys() as [$type, $id]) {
                $q->orWhere(fn ($k) => $k->where('subject_type', $type)->where('subject_id', $id));
            }
        });
    }

    /**
     * The record's consent, for the team. «Refused» (answered no without ever
     * saying yes) and «withdrawn» (said yes, then took it back) are different
     * answers and are shown as such (#1247 validation). «Requested» only once
     * the invite email with the link actually went out: a policy (no client
     * email, WhatsApp still simulated) or an email that was off or failed
     * asked nobody.
     *
     * @return array{state: string, label: string, at_formatted: ?string}
     */
    public static function consentState(?TeamRecordingConsent $c, bool $hasEmail = true): array
    {
        $fmt = fn (?CarbonInterface $t) => $t?->copy()->timezone('Europe/Lisbon')->format('d/m/Y H:i');
        $notAsked = $hasEmail
            ? 'Consentimento para gravar ainda não pedido ao cliente: pede-se no primeiro convite por email em que a Mida faz a ata.'
            : 'Consentimento para gravar ainda não pedido ao cliente: sem email do cliente, só poderá ser pedido por WhatsApp quando o envio real estiver ligado.';

        return match (true) {
            $c !== null && $c->withdrawn_at !== null && $c->accepted_at === null => ['state' => 'refused', 'label' => 'O cliente recusou a gravação: a Mida não entra.', 'at_formatted' => $fmt($c->withdrawn_at)],
            $c !== null && $c->withdrawn_at !== null => ['state' => 'withdrawn', 'label' => 'O cliente retirou o consentimento para gravar: a Mida não entra.', 'at_formatted' => $fmt($c->withdrawn_at)],
            $c === null || $c->requested_at === null && $c->accepted_at === null => ['state' => 'none', 'label' => $notAsked, 'at_formatted' => null],
            $c->accepted_at !== null => ['state' => 'given', 'label' => 'O cliente autorizou a Mida a gravar e fazer a ata.', 'at_formatted' => $fmt($c->accepted_at)],
            default => ['state' => 'pending', 'label' => 'Consentimento para gravar pedido, à espera do cliente: sem ele a Mida não entra.', 'at_formatted' => $fmt($c->requested_at)],
        };
    }

    /**
     * Marca a reunião e envia o convite.
     *
     * @param  array{conversation:Conversation,client_name:?string,phone:?string,email:?string,related:?Model}  $subject
     */
    public static function schedule(User $user, array $subject, string $platform, string $joinUrl, CarbonInterface $startsAt, bool $withMida): TeamMeeting
    {
        /** @var Conversation $conversation */
        $conversation = $subject['conversation'];
        [$meeting, $consentUrl, $consentId] = DB::transaction(function () use ($user, $subject, $conversation, $platform, $joinUrl, $startsAt, $withMida) {
            $consentUrl = null;
            $consentId = null;
            if ($withMida) {
                $consent = self::consentFor($conversation);
                // Pedido uma vez: só um registo sem pedido nenhum leva a ligação.
                // Um pedido ainda por responder também a leva (é o mesmo token);
                // dado ou retirado, não se volta a pedir.
                if ($consent === null) {
                    $consent = TeamRecordingConsent::create([
                        'subject_type' => $conversation->subjectType,
                        'subject_id' => $conversation->subjectId,
                        'token' => Str::random(64),
                        // Set by sendEmail() once the link really went out.
                        'requested_at' => null,
                    ]);
                }
                if ($consent->accepted_at === null && $consent->withdrawn_at === null) {
                    $consentUrl = route('public.team-recording-consent.show', ['token' => $consent->token]);
                    $consentId = $consent->id;
                }
            }

            $meeting = TeamMeeting::create([
                'team' => $conversation->team(),
                'subject_type' => $conversation->subjectType,
                'subject_id' => $conversation->subjectId,
                'platform' => $platform,
                'join_url' => $joinUrl,
                'starts_at' => $startsAt,
                'with_mida' => $withMida,
                'authority_version' => $withMida ? \App\Services\MidaMeet\MeetingAuthority::VERSION : null,
                'created_by' => $user->id,
            ]);

            $when = $startsAt->copy()->timezone('Europe/Lisbon')->format('d/m/Y \à\s H:i');
            // Guardado com um marcador no lugar da ligação do consentimento: o
            // texto aparece a quem abre o registo (#1247 review, t3y MED-1).
            $text = TeamWhatsAppTemplates::meetingInvite($subject['client_name'], $user->name, MidaMeeting::PLATFORMS[$platform], $when, $joinUrl,
                $consentUrl !== null ? TeamWhatsAppTemplates::CONSENT_LINK_PLACEHOLDER : null);
            // A whatsapp_messages id (LF-100389 phase 2).
            $wa = TeamWhatsApp::recordOutbound($user, $conversation, $subject['phone'], $text);
            $meeting->forceFill(['invite_whatsapp_message_id' => $wa->id])->save();

            return [$meeting, $consentUrl, $consentId];
        });

        self::sendEmail($meeting, $user, $subject, $consentUrl, $consentId);

        return $meeting;
    }

    private static function sendEmail(TeamMeeting $meeting, User $user, array $subject, ?string $consentUrl, ?int $consentId): void
    {
        $email = trim((string) ($subject['email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $meeting->forceFill(['invite_email_status' => TeamMeeting::EMAIL_NO_ADDRESS])->save();

            return;
        }
        if (! EmailNotificationService::isEnabled(self::TYPE_KEY)) {
            $meeting->forceFill(['invite_email' => $email, 'invite_email_status' => TeamMeeting::EMAIL_DISABLED])->save();

            return;
        }

        $first = trim((string) strtok(trim((string) $subject['client_name']), ' '));
        try {
            $ok = EmailNotificationService::send(self::TYPE_KEY, [
                'team' => $meeting->team,
                'client_name' => $first,
                'consultant_name' => $user->name,
                'platform_label' => MidaMeeting::PLATFORMS[$meeting->platform],
                'when' => $meeting->starts_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y \à\s H:i'),
                'join_url' => $meeting->join_url,
                'consent_url' => $consentUrl,
            ], $subject['related'] ?? null, $email);
        } catch (\Throwable $e) {
            // Sem a mensagem: pode trazer o endereço do cliente (#1247 LOW-1).
            Log::warning("Convite da reunião #{$meeting->id}: email falhou — " . $e::class);
            $ok = false;
        }

        $meeting->forceFill(['invite_email' => $email, 'invite_email_status' => $ok ? TeamMeeting::EMAIL_SENT : TeamMeeting::EMAIL_FAILED])->save();

        // The consent counts as asked only when the client's email carrying
        // the link went out (#1247 validation).
        if ($ok && $consentId !== null) {
            TeamRecordingConsent::whereKey($consentId)->whereNull('requested_at')->update(['requested_at' => now()]);
        }
    }

    /** O separador «Reunião»: plataformas, consentimento e as reuniões do registo. */
    public static function panel(Conversation $conversation, bool $hasEmail, string $scheduleRoute): array
    {
        return [
            'platforms' => collect(MidaMeeting::PLATFORMS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'consent' => self::consentState(self::consentFor($conversation), $hasEmail),
            'has_email' => $hasEmail,
            'authority_text' => \App\Services\MidaMeet\MeetingAuthority::TEXT,
            'route' => $scheduleRoute,
        ];
    }

    /** As reuniões do registo, como itens da linha do tempo. */
    public static function timelineItems(Conversation $conversation): array
    {
        $consent = self::consentState(self::consentFor($conversation))['state'];

        return self::ofRecord($conversation)
            ->with('creator:id,name')
            ->orderByDesc('id')
            ->limit(TeamWhatsApp::PANEL_LIMIT)
            ->get()
            ->map(function (TeamMeeting $m) use ($consent) {
                $via = match ($m->invite_email_status) {
                    TeamMeeting::EMAIL_SENT => 'convite por email e WhatsApp (simulação)',
                    TeamMeeting::EMAIL_FAILED => 'o email do convite falhou · WhatsApp (simulação)',
                    TeamMeeting::EMAIL_DISABLED => 'email de convite desligado nas Definições · WhatsApp (simulação)',
                    default => 'sem email do cliente · convite só por WhatsApp (simulação)',
                };

                return [
                    'key' => 'meet-' . $m->id,
                    'channel' => 'meeting',
                    'direction' => 'outbound',
                    'author' => $m->creator?->name ?? 'Equipa',
                    'body' => 'Reunião ' . (MidaMeeting::PLATFORMS[$m->platform] ?? $m->platform) . ' marcada para '
                        . $m->starts_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y H:i') . ' · ' . $via,
                    'status_label' => ! $m->with_mida ? 'Sem a Mida' : match ($consent) {
                        'given' => 'A Mida faz a ata',
                        'withdrawn' => 'Mida: consentimento retirado',
                        'refused' => 'Mida: o cliente recusou',
                        'none' => 'Mida: consentimento por pedir',
                        default => 'Mida: à espera do consentimento',
                    },
                    // An erased meeting has no link left to open.
                    'join_url' => str_starts_with((string) $m->join_url, 'https://') ? $m->join_url : null,
                    'at' => $m->created_at?->toIso8601String(),
                    'at_formatted' => $m->created_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
                ];
            })
            ->all();
    }

    /**
     * LF-100389 phase 2 — a record's meetings and recording consent move to
     * another key (a deleted policy's to its proposal). The consent is unique
     * per record: when the target already has one, that one is the answer the
     * team was shown (consentFor reads the proposal first) and the moved
     * record's goes.
     */
    public static function handOver(string $fromType, int $fromId, string $toType, int $toId): void
    {
        TeamMeeting::where('subject_type', $fromType)->where('subject_id', $fromId)
            ->update(['subject_type' => $toType, 'subject_id' => $toId]);

        $from = TeamRecordingConsent::where('subject_type', $fromType)->where('subject_id', $fromId);
        if (TeamRecordingConsent::where('subject_type', $toType)->where('subject_id', $toId)->exists()) {
            $from->delete();
        } else {
            $from->update(['subject_type' => $toType, 'subject_id' => $toId]);
        }
    }

    /**
     * LF-100389 phase 2 — the insurance RGPD erasure of a proposal
     * (InsuranceRgpdErasure): the meetings stay as the fact that they existed
     * and when, without the join link (it can name the client) or the invite
     * address; the recording consent keeps its dates, token and IP as the
     * proof (as the insurance RGPD consents do) and loses the browser string.
     */
    public static function anonymise(string $subjectType, int $subjectId, string $placeholder): void
    {
        TeamMeeting::where('subject_type', $subjectType)->where('subject_id', $subjectId)->get()
            // Through the model: join_url is stored encrypted.
            ->each(fn (TeamMeeting $m) => $m->forceFill(['join_url' => $placeholder, 'invite_email' => null])->save());
        TeamRecordingConsent::where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->update(['accepted_user_agent' => null, 'updated_at' => now()]);
    }

    /** Apaga reuniões e consentimento de um registo que deixou de existir. */
    public static function forgetSubject(string $subjectType, int $subjectId): int
    {
        TeamRecordingConsent::where('subject_type', $subjectType)->where('subject_id', $subjectId)->delete();

        return TeamMeeting::where('subject_type', $subjectType)->where('subject_id', $subjectId)->delete();
    }
}
