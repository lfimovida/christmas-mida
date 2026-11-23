<?php

namespace App\Services\TeamWhatsApp;

/**
 * LF-1772 — modelos de WhatsApp das equipas, escritos a partir dos emails que
 * já enviamos ao cliente (o mesmo pedido, em poucas linhas).
 *
 * Fora da janela de 24 h a Meta só deixa enviar um modelo aprovado. Estes
 * textos ainda NÃO estão aprovados: quem os submete à Meta é o Ricardo
 * (decisão do André, 15/11). Até lá o painel diz «por aprovar na Meta» e,
 * como na fase 1 do LF-100389, nada sai: a mensagem grava-se como simulação.
 *
 * {nome} = primeiro nome do cliente (sem nome: «Olá!»); {consultor} = nome de quem envia.
 */
final class TeamWhatsAppTemplates
{
    public const TEMPLATES = [
        'imobiliario' => [
            // real_estate_property_documents_request
            'documentos_imovel' => [
                'label' => 'Pedido de documentos do imóvel',
                'from_email' => 'Documentos do imóvel',
                'text' => 'Olá {nome}! Para podermos promover o seu imóvel precisamos de alguns documentos. Enviámos-lhe por email o link para os enviar, um a um, em PDF ou numa fotografia legível. Qualquer dúvida, estou disponível. {consultor}, Grupo L&F',
            ],
            // real_estate_owner_reminder
            'lembrete_acao' => [
                'label' => 'Lembrete: o processo aguarda a sua ação',
                'from_email' => 'Lembrete ao proprietário',
                'text' => 'Olá {nome}! O processo de mediação do seu imóvel aguarda um passo da sua parte para continuar. Enviámos-lhe os detalhes por email. Se precisar de ajuda, responda a esta mensagem. {consultor}, Grupo L&F',
            ],
            // real_estate_cpcv_signature_request
            'cpcv_assinado' => [
                'label' => 'Falta o CPCV assinado',
                'from_email' => 'CPCV assinado',
                'text' => 'Olá {nome}! Para avançarmos com o negócio falta-nos o contrato-promessa (CPCV) assinado. Pode enviá-lo pelo link que seguiu por email: basta o PDF ou uma fotografia legível de todas as páginas. {consultor}, Grupo L&F',
            ],
        ],
        'seguros' => [
            // policy_created_client
            'apolice_emitida' => [
                // U1: true only once the policy exists (not on a pending proposal).
                'requires_policy' => true,
                'label' => 'Apólice emitida',
                'from_email' => 'Apólice emitida (pedido de feedback)',
                'text' => 'Olá {nome}! A sua apólice foi emitida. Obrigado pela confiança no Grupo L&F. Se tiver alguma dúvida sobre a apólice, responda a esta mensagem. {consultor}, Grupo L&F',
            ],
        ],
    ];

    /** Os modelos de uma equipa, já preenchidos para o painel. */
    public static function forTeam(string $team, ?string $clientName, ?string $consultantName): array
    {
        $out = [];
        foreach (self::TEMPLATES[$team] ?? [] as $key => $tpl) {
            $out[] = [
                'key' => $key,
                'label' => $tpl['label'],
                'from_email' => $tpl['from_email'],
                'text' => self::fill($tpl['text'], $clientName, $consultantName),
                'meta_approved' => false,
            ];
        }

        return $out;
    }

    /** The templates true for this conversation now (LF-100389 phase 2, U1). */
    public static function forConversation(Conversation $conversation, ?string $clientName, ?string $consultantName): array
    {
        return array_values(array_filter(
            self::forTeam($conversation->team(), $clientName, $consultantName),
            fn (array $t) => self::appliesTo($t['key'], $conversation),
        ));
    }

    /** A template that needs an issued policy is refused before there is one. */
    public static function appliesTo(string $key, Conversation $conversation): bool
    {
        return empty(self::TEMPLATES[$conversation->team()][$key]['requires_policy']) || $conversation->hasPolicy();
    }

    /** O texto final de um modelo; null quando a chave não é desta equipa. */
    public static function render(string $team, string $key, ?string $clientName, ?string $consultantName): ?string
    {
        $tpl = self::TEMPLATES[$team][$key] ?? null;

        return $tpl === null ? null : self::fill($tpl['text'], $clientName, $consultantName);
    }

    /**
     * LF-1772 (fatia 2) — o convite para uma reunião marcada nas Comunicações.
     * Não está em TEMPLATES (não aparece no seletor do WhatsApp: precisa da
     * data e da ligação). Também precisa de aprovação da Meta (Ricardo).
     */
    public const MEETING_INVITE = 'Olá {nome}! Marcámos uma reunião consigo por {plataforma} para {quando} (hora de Portugal continental). Ligação: {ligacao}{gravacao} {consultor}, Grupo L&F';

    public const MEETING_CONSENT = ' A Mida, a assistente da L&F, gostaria de gravar a reunião e fazer a ata: só o fará com a sua autorização, que pode dar ou recusar aqui: {consentimento}';

    /**
     * #1247 review (t3y MED-1): what the STORED invite shows where the client's
     * consent link goes. The stored body is shown to every colleague on the
     * record, and the link lets whoever holds it decide for the client. A real
     * send (phase 2) builds the link from the consent token at send time and
     * puts it in place of this text, in the message that leaves only.
     */
    public const CONSENT_LINK_PLACEHOLDER = '[ligação pessoal do cliente]';

    public static function meetingInvite(?string $clientName, ?string $consultantName, string $platformLabel, string $when, string $joinUrl, ?string $consentUrl): string
    {
        $text = strtr(self::MEETING_INVITE, [
            '{gravacao}' => $consentUrl !== null ? self::MEETING_CONSENT : '',
        ]);
        // Nome e consultor primeiro: uma ligação com «{nome}» lá dentro fica intacta.
        return strtr(self::fill($text, $clientName, $consultantName), [
            '{plataforma}' => $platformLabel,
            '{quando}' => $when,
            '{ligacao}' => $joinUrl,
            '{consentimento}' => (string) $consentUrl,
        ]);
    }

    private static function fill(string $text, ?string $clientName, ?string $consultantName): string
    {
        $first = trim((string) strtok(trim((string) $clientName), ' '));
        // The RVS holder name comes in capitals («MARIA»): greet «Maria». A name
        // already in mixed or lower case is the client's own spelling: keep it.
        if ($first !== '' && mb_strtoupper($first, 'UTF-8') === $first && mb_strtolower($first, 'UTF-8') !== $first) {
            $first = mb_convert_case(mb_strtolower($first, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
        }
        // No known name: greet without one («Olá!»), never with a role or «cliente».
        $text = $first !== '' ? str_replace('{nome}', $first, $text) : str_replace(' {nome}', '', $text);
        $consultant = trim((string) $consultantName);

        return $consultant !== ''
            ? str_replace('{consultor}', $consultant, $text)
            : str_replace('{consultor}, ', '', $text);
    }
}
