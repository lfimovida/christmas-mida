<?php

namespace App\Services\TeamWhatsApp;

use App\Http\Controllers\ProposalsController;
use App\Models\ClientContactConsent;
use App\Models\GeneralSetting;
use App\Models\InsuranceClientEmailLog;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Models\TeamWhatsAppMessage;
use App\Models\User;
use App\Services\Reminders\ClientContactResolver;
use App\Support\Features;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;

/**
 * LF-100389 (fase 1) — a conversa WhatsApp das equipas de Seguros e
 * Imobiliário com o cliente de uma apólice ou de um processo de imobiliário.
 *
 * FASE 1 NÃO ENVIA NADA. Não há aqui, nem em nada que isto chame, um pedido
 * HTTP: «enviar» grava a mensagem com o estado `simulated` («Simulação — não
 * enviado») e mais nada. O WhatsAppService do crédito não é usado. O envio real
 * pela Meta (um phone_number_id por equipa) é a fase 2 (Ricardo).
 *
 * Quem vê e quem escreve segue a página onde o painel está:
 *  - apólice: ProposalsController::policyViewDenial + policyShowsClientTo (um
 *    coordenador que não vê o cliente da apólice também não vê a conversa);
 *  - imobiliário: RealEstateProcessController::canOpen + visibleTo, e escreve
 *    quem pode pôr uma nota no processo.
 */
final class TeamWhatsApp
{
    public const TEAMS = [
        'seguros' => 'Seguros',
        'imobiliario' => 'Imobiliário',
    ];

    public const SUBJECT_POLICY = 'policy';

    public const SUBJECT_REAL_ESTATE = 'real_estate_process';

    public const MAX_BODY = 2000;

    /** Mensagens mostradas no painel (as mais recentes). */
    public const PANEL_LIMIT = 200;

    /** LF-1772: a janela de serviço da Meta (texto livre) dura 24 h depois da última mensagem do cliente. */
    public const WINDOW_HOURS = 24;

    /** @return array{phone: ?string, active: bool} */
    public static function teamNumber(string $team): array
    {
        $phone = GeneralSetting::getValue("whatsapp_team_{$team}_phone");

        return [
            'phone' => is_string($phone) && trim($phone) !== '' ? trim($phone) : null,
            'active' => (bool) GeneralSetting::getValue("whatsapp_team_{$team}_active", false),
        ];
    }

    /**
     * Quem vê e muda os números das equipas: só CEO e SuperAdmin (card, §2).
     * A página das Definições de email abre também ao MarketingDirector; o
     * bloco dos números não (revisão de segurança, t44).
     */
    public const SETTINGS_ROLES = ['CEO', 'SuperAdmin'];

    public static function canManageSettings(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::SETTINGS_ROLES);
    }

    /** O que as Definições de email mostram e editam. */
    public static function settings(): array
    {
        $out = [];
        foreach (self::TEAMS as $team => $label) {
            $out[] = ['team' => $team, 'label' => $label] + self::teamNumber($team);
        }

        return $out;
    }

    public static function saveSettings(array $teams, ?int $userId): void
    {
        foreach (self::TEAMS as $team => $label) {
            if (! array_key_exists($team, $teams)) {
                continue;
            }
            $row = $teams[$team];
            GeneralSetting::updateOrCreate(
                ['key' => "whatsapp_team_{$team}_phone"],
                ['value' => $row['phone'] ?? null, 'type' => 'string']
            );
            GeneralSetting::updateOrCreate(
                ['key' => "whatsapp_team_{$team}_active"],
                ['value' => ! empty($row['active']) ? 'true' : 'false', 'type' => 'boolean']
            );
        }
        GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_teams_changed_by'],
            ['value' => $userId !== null ? (string) $userId : null, 'type' => 'integer']
        );
    }

    // ------------------------------------------------------------- acesso

    public static function policyVisibleTo(?User $user, Policy $policy): bool
    {
        return $user !== null
            && $user->can_access_insurance
            && ProposalsController::policyViewDenial($user, $policy) === null
            && ProposalsController::policyShowsClientTo($user, $policy);
    }

    /**
     * Quem ESCREVE ao cliente de uma apólice (a página da apólice é só de
     * leitura; esta é a sua primeira escrita). Quem vê a apólice e é: o dono da
     * apólice, a chefia de equipa que já a vê (DE/DDJ), a Coordenadora
     * Administrativa (equipa de seguros) ou o CEO. A Diretora Financeira e um
     * Coordenador que não é o dono só leem.
     */
    public const POLICY_WRITE_ROLES = ['CEO', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector'];

    public static function policyWritableBy(?User $user, Policy $policy): bool
    {
        return self::policyVisibleTo($user, $policy)
            && ((int) $policy->user_id === (int) $user->id || $user->hasAnyRole(self::POLICY_WRITE_ROLES));
    }

    // ------------------------------------------------------------- painéis

    /**
     * The client's real name, or null when none is known. The templates are
     * filled with this one value both in the panel preview and when sending,
     * so what the team reads is what is recorded (and, in phase 2, sent).
     * A role label («Tomador», «Proprietário») is only a display fallback.
     */
    public static function policyClientName(?array $contact, Policy $policy): ?string
    {
        $name = trim((string) (($contact['name'] ?? null) ?: $policy->holder_name));

        return $name !== '' ? $name : null;
    }

    public static function realEstateClientName(RealEstateProcess $process): ?string
    {
        $name = trim((string) $process->owner_name);

        return $name !== '' ? $name : null;
    }

    public static function panelForPolicy(?User $user, Policy $policy): ?array
    {
        if (! Features::whatsappTeams() || ! self::policyVisibleTo($user, $policy)) {
            return null;
        }

        $contact = ClientContactResolver::for([$policy->taxpayer_number], [$policy->id])
            ->contact($policy->taxpayer_number, $policy->id, $policy->holder_name);
        $e164 = PhoneNumber::toE164($contact['phone'] ?? null);
        // LF-1773: the client's WhatsApp answer (null = never asked, or no
        // in-app policyholder to ask it on). Off with
        // INSURANCE_CONTACT_CONSENT_ENABLED: the panel of phase 1.
        $consentOn = ClientContactConsent::insuranceEnabled();
        $hasInAppHolder = Policyholder::forPolicy($policy) !== null;
        $whatsapp = $consentOn ? self::policyWhatsAppAnswer($policy) : null;

        return self::panel(
            team: 'seguros',
            subjectType: self::SUBJECT_POLICY,
            subjectId: (int) $policy->id,
            clientName: self::policyClientName($contact, $policy) ?? 'Tomador',
            clientRole: 'Tomador',
            greetName: self::policyClientName($contact, $policy),
            // LF-100239: a página só mostra o contacto quando há razão para
            // ligar; o painel nunca mostra o número inteiro, para não ser o
            // atalho que essa regra fecha.
            clientPhoneLabel: $e164 ? self::masked($e164) : null,
            phoneUsable: $e164 !== null,
            consent: ! $consentOn
                ? ['ok' => false, 'label' => 'Consentimento WhatsApp por registar (os seguros ainda não o recolhem)']
                : match ($whatsapp) {
                    true => ['ok' => true, 'label' => 'O cliente autorizou o contacto por WhatsApp.'],
                    false => ['ok' => false, 'label' => 'Sem envio por WhatsApp: o cliente não autorizou este canal (as mensagens abaixo são anteriores). Se o cliente mudar de ideias, usa «Alterar» na autorização de contacto.'],
                    default => ['ok' => false, 'label' => $hasInAppHolder
                        ? 'Autorização de WhatsApp por perguntar: pergunta ao cliente e usa «Alterar» na autorização de contacto.'
                        : 'Autorização de WhatsApp por registar: esta apólice não tem tomador emitido na plataforma, onde a pergunta é feita.'],
                },
            // LF-1773: «Não» closes the composer and the meeting invite (the
            // controller refuses them too); «not asked» stays as in phase 1.
            canWrite: self::policyWritableBy($user, $policy) && $whatsapp !== false,
            senderName: $user->name,
            // LF-1773: the automatic emails to the client, sent or held back.
            emails: $consentOn ? self::policyEmails($policy) : [],
            sendRoute: route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]),
            injectRoute: route('team-whatsapp.simulate-inbound', ['subject' => 'apolice', 'id' => $policy->id]),
            // LF-1772 fatia 2: as apólices não têm email do cliente.
            meeting: TeamMeetings::panel(self::SUBJECT_POLICY, (int) $policy->id, false, route('team-whatsapp.meeting', ['subject' => 'apolice', 'id' => $policy->id])),
            writeBlockedLabel: $whatsapp === false && self::policyWritableBy($user, $policy)
                ? 'Sem mensagens nem convites por WhatsApp: o cliente não autorizou este canal.'
                : null,
        );
    }

    public static function panelForRealEstate(?User $user, RealEstateProcess $process, bool $canWrite): ?array
    {
        if (! Features::whatsappTeams() || $user === null) {
            return null;
        }

        $e164 = PhoneNumber::toE164($process->owner_phone);
        $signed = $process->rgpdSigned();

        return self::panel(
            team: 'imobiliario',
            subjectType: self::SUBJECT_REAL_ESTATE,
            subjectId: (int) $process->id,
            clientName: self::realEstateClientName($process) ?? 'Proprietário',
            clientRole: 'Proprietário',
            greetName: self::realEstateClientName($process),
            // O número do proprietário já está na própria página.
            clientPhoneLabel: $e164,
            phoneUsable: $e164 !== null,
            consent: $signed
                ? ['ok' => true, 'label' => 'RGPD do proprietário assinado · consentimento WhatsApp por registar']
                : ['ok' => false, 'label' => 'RGPD do proprietário por assinar · consentimento WhatsApp por registar'],
            canWrite: $canWrite,
            senderName: $user->name,
            emails: self::realEstateEmails($process),
            sendRoute: route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]),
            injectRoute: route('team-whatsapp.simulate-inbound', ['subject' => 'imobiliario', 'id' => $process->id]),
            meeting: TeamMeetings::panel(self::SUBJECT_REAL_ESTATE, (int) $process->id,
                filter_var((string) $process->owner_email, FILTER_VALIDATE_EMAIL) !== false,
                route('team-whatsapp.meeting', ['subject' => 'imobiliario', 'id' => $process->id])),
        );
    }

    private static function panel(
        string $team, string $subjectType, int $subjectId, string $clientName, string $clientRole, ?string $greetName,
        ?string $clientPhoneLabel, bool $phoneUsable, array $consent, bool $canWrite,
        ?string $senderName, array $emails, string $sendRoute, string $injectRoute,
        ?array $meeting = null,
        ?string $writeBlockedLabel = null,
    ): array {
        $number = self::teamNumber($team);
        $messages = TeamWhatsAppMessage::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(self::PANEL_LIMIT)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (TeamWhatsAppMessage $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'body' => $m->body,
                'status' => $m->status,
                'status_label' => self::statusLabel($m),
                'author' => $m->direction === 'outbound' ? ($m->user?->name ?? 'Equipa') : $clientName,
                'at' => $m->created_at?->toIso8601String(),
                'at_formatted' => $m->created_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
            ])
            ->all();

        return [
            'team' => $team,
            'team_label' => self::TEAMS[$team],
            'team_phone' => $number['phone'],
            'team_active' => $number['active'],
            'client_name' => $clientName,
            'client_role' => $clientRole,
            'client_phone' => $clientPhoneLabel,
            'phone_usable' => $phoneUsable,
            'consent' => $consent,
            // Fase 1: sem número ainda se pode simular (nada sai); a fase 2
            // passa a exigir um número utilizável (e consentimento).
            'can_write' => $canWrite,
            'can_simulate_inbound' => $canWrite && self::inboundSimulatorAvailable(),
            'simulation' => true,
            'max_body' => self::MAX_BODY,
            'messages' => $messages,
            // LF-1772: Comunicações = WhatsApp + emails ao cliente, mais recente em cima.
            // LF-1772 fatia 2: + as reuniões marcadas.
            'timeline' => self::timeline($messages, array_merge($emails, TeamMeetings::timelineItems($subjectType, $subjectId))),
            'window' => self::window($subjectType, $subjectId),
            'templates' => TeamWhatsAppTemplates::forTeam($team, $greetName, $senderName),
            'routes' => ['send' => $sendRoute, 'simulate_inbound' => $injectRoute],
            'meeting' => $meeting,
            'write_blocked_label' => $writeBlockedLabel,
        ];
    }

    /**
     * LF-1772: a janela de 24 h. Aberta até 24 h depois da última mensagem
     * recebida do cliente; sem nenhuma, fechada (só modelo). Fase 1: as
     * recebidas são simuladas, e contam na mesma, para a demonstração.
     *
     * @return array{open: bool, until: ?string, until_formatted: ?string}
     */
    public static function window(string $subjectType, int $subjectId, ?\Carbon\CarbonInterface $now = null): array
    {
        $last = TeamWhatsAppMessage::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('direction', 'inbound')
            ->max('created_at');
        if ($last === null) {
            return ['open' => false, 'until' => null, 'until_formatted' => null];
        }
        $until = \Illuminate\Support\Carbon::parse($last)->addHours(self::WINDOW_HOURS);
        $now ??= now();

        return [
            'open' => $now->lt($until),
            'until' => $until->toIso8601String(),
            'until_formatted' => $until->copy()->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
        ];
    }

    /**
     * LF-1773 — the WhatsApp answer of the policy's in-app policyholder: true,
     * false, or null when never asked (or no in-app policyholder).
     */
    public static function policyWhatsAppAnswer(Policy $policy): ?bool
    {
        $holder = Policyholder::forPolicy($policy);

        return $holder ? ClientContactConsent::currentFor($holder)[ClientContactConsent::CHANNEL_WHATSAPP] : null;
    }

    /** LF-1773 — friendly names of the insurance client emails, for the timeline. */
    private const POLICY_EMAIL_NAMES = [
        'policy_created_client' => 'Apólice emitida — pedido de opinião',
        'policy_payment_overdue_client' => 'Aviso de pagamento em atraso',
    ];

    /**
     * LF-1773 — the automatic emails to the policy's client, as the platform
     * logged them: sent, held back for lack of authorisation, or failed.
     */
    public static function policyEmails(Policy $policy): array
    {
        return InsuranceClientEmailLog::query()
            ->where('policy_id', $policy->id)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(self::PANEL_LIMIT)
            ->get()
            ->map(fn (InsuranceClientEmailLog $l) => [
                'key' => 'email-' . $l->id,
                'channel' => 'email',
                'direction' => 'outbound',
                'author' => 'Envio automático',
                'body' => self::POLICY_EMAIL_NAMES[$l->email_type_key] ?? $l->email_type_key,
                'status_label' => match ($l->status) {
                    InsuranceClientEmailLog::STATUS_BLOCKED => 'Não enviado: cliente sem autorização de contacto por email',
                    InsuranceClientEmailLog::STATUS_FAILED => 'Falhou o envio',
                    default => 'Enviado',
                },
                'at' => $l->sent_at?->toIso8601String(),
                'at_formatted' => $l->sent_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
            ])
            ->all();
    }

    /**
     * Emails ao proprietário que a plataforma regista por processo: os
     * lembretes (automáticos e manuais). O endereço já está na página.
     */
    public static function realEstateEmails(RealEstateProcess $process): array
    {
        return RealEstateReminderLog::query()
            ->where('real_estate_process_id', $process->id)
            ->with('sender:id,name')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(self::PANEL_LIMIT)
            ->get()
            ->map(fn (RealEstateReminderLog $l) => [
                'key' => 'email-' . $l->id,
                'channel' => 'email',
                'direction' => 'outbound',
                'author' => $l->kind === RealEstateReminderLog::KIND_AUTO ? 'Envio automático' : ($l->sender?->name ?? 'Equipa'),
                'body' => 'Assunto: ' . ($l->subject ?: 'Lembrete'),
                'status_label' => $l->kind === RealEstateReminderLog::KIND_AUTO ? 'Lembrete automático' : 'Lembrete enviado',
                'at' => $l->sent_at?->toIso8601String(),
                'at_formatted' => $l->sent_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
            ])
            ->all();
    }

    /** Uma lista só, mais recente em cima. */
    private static function timeline(array $messages, array $emails): array
    {
        $items = array_map(fn (array $m) => [
            'key' => 'wa-' . $m['id'],
            'channel' => 'whatsapp',
            'direction' => $m['direction'],
            'author' => $m['author'],
            'body' => $m['body'],
            'status_label' => $m['status_label'],
            'at' => $m['at'],
            'at_formatted' => $m['at_formatted'],
        ], $messages);
        $items = array_merge($items, $emails);
        // Por instante (não por texto: os ISO podem vir com fusos diferentes);
        // empate: a ordem em que foram gravadas (id), para ser estável.
        usort($items, fn ($a, $b) => [strtotime((string) $b['at']), $b['channel'], (int) substr($b['key'], strrpos($b['key'], '-') + 1)]
            <=> [strtotime((string) $a['at']), $a['channel'], (int) substr($a['key'], strrpos($a['key'], '-') + 1)]);

        return $items;
    }

    /**
     * O selo de cada mensagem. Fase 1: a equipa «não enviou» e o cliente «não
     * escreveu de verdade»; uma recebida nunca diz «não enviado».
     */
    public static function statusLabel(TeamWhatsAppMessage $m): string
    {
        if ($m->status === TeamWhatsAppMessage::STATUS_SIMULATED) {
            return $m->direction === 'inbound' ? 'Simulação — recebida' : 'Simulação — não enviado';
        }

        return $m->status;
    }

    /** O botão «Simular mensagem do cliente»: só fora de produção. */
    public static function inboundSimulatorAvailable(): bool
    {
        return Features::whatsappTeams() && ! app()->environment('production');
    }

    // ------------------------------------------------------------- escrita

    /**
     * «Enviar»: grava a mensagem como simulação. NÃO há chamada à Meta.
     */
    public static function recordOutbound(User $user, string $team, string $subjectType, int $subjectId, ?string $clientPhone, string $body): TeamWhatsAppMessage
    {
        return TeamWhatsAppMessage::create([
            'team' => $team,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'direction' => 'outbound',
            'phone' => $clientPhone,
            'team_phone' => self::teamNumber($team)['phone'],
            'body' => $body,
            'status' => TeamWhatsAppMessage::STATUS_SIMULATED,
            'user_id' => $user->id,
        ]);
    }

    /** DEV: uma mensagem «do cliente», para a demonstração mostrar os dois sentidos. */
    public static function recordSimulatedInbound(string $team, string $subjectType, int $subjectId, ?string $clientPhone, string $body): TeamWhatsAppMessage
    {
        return TeamWhatsAppMessage::create([
            'team' => $team,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'direction' => 'inbound',
            'phone' => $clientPhone,
            'team_phone' => self::teamNumber($team)['phone'],
            'body' => $body,
            'status' => TeamWhatsAppMessage::STATUS_SIMULATED,
            'user_id' => null,
        ]);
    }

    /** Apaga a conversa de uma apólice/processo que deixou de existir. */
    public static function forgetSubject(string $subjectType, int $subjectId): int
    {
        TeamMeetings::forgetSubject($subjectType, $subjectId);

        return TeamWhatsAppMessage::where('subject_type', $subjectType)->where('subject_id', $subjectId)->delete();
    }

    /** +351 912 345 678 → +351 9•• ••• 678 */
    public static function masked(string $e164): string
    {
        $digits = preg_replace('/\D/', '', $e164);
        if (str_starts_with($e164, '+351') && strlen($digits) === 12) {
            $n = substr($digits, 3);

            return '+351 ' . $n[0] . '•• ••• ' . substr($n, -3);
        }

        return str_repeat('•', max(0, strlen($digits) - 3)) . substr($digits, -3);
    }
}
