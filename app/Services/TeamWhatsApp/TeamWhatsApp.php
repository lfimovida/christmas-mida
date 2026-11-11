<?php

namespace App\Services\TeamWhatsApp;

use App\Http\Controllers\ProposalsController;
use App\Models\GeneralSetting;
use App\Models\Policy;
use App\Models\RealEstateProcess;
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

    public static function panelForPolicy(?User $user, Policy $policy): ?array
    {
        if (! Features::whatsappTeams() || ! self::policyVisibleTo($user, $policy)) {
            return null;
        }

        $contact = ClientContactResolver::for([$policy->taxpayer_number], [$policy->id])
            ->contact($policy->taxpayer_number, $policy->id, $policy->holder_name);
        $e164 = PhoneNumber::toE164($contact['phone'] ?? null);

        return self::panel(
            team: 'seguros',
            subjectType: self::SUBJECT_POLICY,
            subjectId: (int) $policy->id,
            clientName: $contact['name'] ?: ($policy->holder_name ?: 'Tomador'),
            clientRole: 'Tomador',
            // LF-100239: a página só mostra o contacto quando há razão para
            // ligar; o painel nunca mostra o número inteiro, para não ser o
            // atalho que essa regra fecha.
            clientPhoneLabel: $e164 ? self::masked($e164) : null,
            phoneUsable: $e164 !== null,
            consent: ['ok' => false, 'label' => 'Consentimento WhatsApp por registar (os seguros ainda não o recolhem)'],
            canWrite: self::policyWritableBy($user, $policy),
            sendRoute: route('team-whatsapp.send', ['subject' => 'apolice', 'id' => $policy->id]),
            injectRoute: route('team-whatsapp.simulate-inbound', ['subject' => 'apolice', 'id' => $policy->id]),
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
            clientName: $process->owner_name ?: 'Proprietário',
            clientRole: 'Proprietário',
            // O número do proprietário já está na própria página.
            clientPhoneLabel: $e164,
            phoneUsable: $e164 !== null,
            consent: $signed
                ? ['ok' => true, 'label' => 'RGPD do proprietário assinado · consentimento WhatsApp por registar']
                : ['ok' => false, 'label' => 'RGPD do proprietário por assinar · consentimento WhatsApp por registar'],
            canWrite: $canWrite,
            sendRoute: route('team-whatsapp.send', ['subject' => 'imobiliario', 'id' => $process->id]),
            injectRoute: route('team-whatsapp.simulate-inbound', ['subject' => 'imobiliario', 'id' => $process->id]),
        );
    }

    private static function panel(
        string $team, string $subjectType, int $subjectId, string $clientName, string $clientRole,
        ?string $clientPhoneLabel, bool $phoneUsable, array $consent, bool $canWrite,
        string $sendRoute, string $injectRoute,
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
            'routes' => ['send' => $sendRoute, 'simulate_inbound' => $injectRoute],
        ];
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
