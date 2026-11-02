<?php

namespace App\Support;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Services\WhatsAppService;

/**
 * LF-1164 — «canais do processo»: por onde saem as notificações AUTOMÁTICAS ao
 * cliente de um processo de crédito (pedido e lembretes de RGPD, pedido e
 * lembretes de documentos, respostas dos bancos, …).
 *
 * A Gestora de Crédito escolhe no detalhe do processo entre:
 *   - «Email»             — nada sai por WhatsApp, mesmo com consentimento;
 *   - «Email + WhatsApp»  — o WhatsApp junta-se ao email para cada titular que
 *                           o autorizou (e só para esse).
 *
 * O email é sempre a base: os seus interruptores e destinatários continuam em
 * Definições de Email (EmailNotificationSetting). Esta escolha só pode TIRAR o
 * WhatsApp, nunca o pôr onde ele não estava: o consentimento do titular, o
 * interruptor geral, o canal do tipo em Definições de Email e a guarda do
 * ambiente de testes continuam todos em WhatsAppService, que pergunta aqui
 * antes de cada envio automático (sendToHolder) e de cada previsão
 * (deliveryPreviewFor). Mensagens diretas da GC (texto livre, ficheiros) não são
 * notificações automáticas e têm o seu próprio seletor.
 *
 * Sem escolha gravada (NULL, todos os processos anteriores a este card) vale
 * DEFAULT = email + WhatsApp: é o que esses processos já faziam, e o cliente que
 * autorizou o WhatsApp continua a recebê-lo até a GC dizer o contrário.
 */
final class ProcessNotificationChannels
{
    public const EMAIL = 'email';

    public const EMAIL_WHATSAPP = 'email_whatsapp';

    public const CHOICES = [self::EMAIL, self::EMAIL_WHATSAPP];

    public const DEFAULT = self::EMAIL_WHATSAPP;

    public const LABELS = [
        self::EMAIL => 'Email',
        self::EMAIL_WHATSAPP => 'Email + WhatsApp',
    ];

    /** A escolha do processo (a gravada, ou a omissão). */
    public static function choice(Proposal $proposal): string
    {
        // Um processo carregado com select() parcial não traz a coluna; a
        // ausência não pode valer «omissão» (que deixa sair WhatsApp): lê-se.
        $stored = array_key_exists('client_notification_channel', $proposal->getAttributes()) || ! $proposal->exists
            ? $proposal->client_notification_channel
            : Proposal::whereKey($proposal->getKey())->value('client_notification_channel');

        return in_array($stored, self::CHOICES, true) ? $stored : self::DEFAULT;
    }

    /**
     * Os canais das notificações automáticas deste processo, antes das guardas
     * do WhatsApp (consentimento por titular, interruptor, tipo, credenciais).
     * Sem processo não há escolha a respeitar: o comportamento de sempre.
     *
     * @return array{email: bool, whatsapp: bool}
     */
    public static function for(?Proposal $proposal): array
    {
        return [
            'email' => true,
            'whatsapp' => $proposal === null || self::choice($proposal) === self::EMAIL_WHATSAPP,
        ];
    }

    /** O processo deixa o WhatsApp sair? (atalho de for()). */
    public static function allowsWhatsApp(?Proposal $proposal): bool
    {
        return self::for($proposal)['whatsapp'];
    }

    /** O processo de um titular (titular → financiamento → processo), ou null. */
    public static function proposalOf(?AccountHolder $holder): ?Proposal
    {
        if (! $holder || ! $holder->funding_proposal_id) {
            return null;
        }

        $proposalId = FundingProposal::whereKey($holder->funding_proposal_id)->value('proposal_id');

        return $proposalId ? Proposal::find($proposalId) : null;
    }

    /**
     * Algum titular deste processo tem consentimento WhatsApp registado? É o que
     * torna a opção «Email + WhatsApp» escolhível (WhatsAppService::optInFor:
     * o próprio consentimento, ou o 2.º titular no mesmo número do 1.º).
     */
    public static function anyHolderConsented(Proposal $proposal): bool
    {
        $holders = WhatsAppService::holdersOf($proposal);

        return $holders->contains(fn (AccountHolder $holder) => WhatsAppService::optInFor($proposal, $holder));
    }

    /**
     * Porque é que «Email + WhatsApp» não pode ser escolhido agora, ou null
     * quando pode: 'whatsapp_off' (o canal está desligado na plataforma) ou
     * 'no_consent' (nenhum titular autorizou).
     */
    public static function whatsappBlockedReason(Proposal $proposal): ?string
    {
        if (! WhatsAppService::enabled()) {
            return 'whatsapp_off';
        }

        return self::anyHolderConsented($proposal) ? null : 'no_consent';
    }

    /**
     * O estado para o cartão do detalhe do processo.
     *
     * @return array{choice: string, is_default: bool, whatsapp_blocked_reason: ?string, effective: string, can_edit: bool, set_by: ?string, set_at: ?string}
     */
    public static function stateFor(Proposal $proposal, bool $canEdit): array
    {
        $choice = self::choice($proposal);
        $blocked = self::whatsappBlockedReason($proposal);

        return [
            'choice' => $choice,
            'is_default' => ! in_array($proposal->client_notification_channel, self::CHOICES, true),
            'whatsapp_blocked_reason' => $blocked,
            // O que sai DE FACTO hoje: com WhatsApp escolhido mas bloqueado, só email.
            'effective' => ($choice === self::EMAIL_WHATSAPP && $blocked === null) ? self::EMAIL_WHATSAPP : self::EMAIL,
            'can_edit' => $canEdit,
            'set_by' => $proposal->client_notification_channel_set_by
                ? \App\Models\User::whereKey($proposal->client_notification_channel_set_by)->value('name')
                : null,
            'set_at' => $proposal->client_notification_channel_set_at
                ? \Illuminate\Support\Carbon::parse($proposal->client_notification_channel_set_at)->format('d-m-Y H:i')
                : null,
        ];
    }
}
