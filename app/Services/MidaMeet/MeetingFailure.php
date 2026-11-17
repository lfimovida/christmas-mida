<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;

/**
 * LF-100505 (demo 12/11, Francisco): o motivo de uma reunião que falhou, em
 * pt-PT simples. O texto técnico do erro (HTTP, códigos do worker, ids) nunca
 * sai daqui: fica só no «Diagnóstico técnico» da página. Devolve sempre uma das
 * frases fixas abaixo, por isso não pode levar dados de ninguém.
 */
final class MeetingFailure
{
    public const COVERAGE = 'Faltou confirmar que todos os participantes foram avisados. Confirme as declarações e envie a Mida de novo.';

    // Neutra de propósito: o worker devolve «Admission not verified» (423, provider_pre_capture_unverified)
    // tanto para uma recusa da plataforma como para falhas de configuração, assinatura ou comunicação.
    public const ADMISSION = 'A Mida não conseguiu confirmar a autorização para entrar na reunião. Confirme que a reunião já começou; se voltar a acontecer, contacte o suporte.';

    // Neutra: inclui a paragem de segurança do worker (unexpected_provider_capture), não só a recusa na reunião.
    public const RECORDING = 'A Mida não conseguiu confirmar a autorização para gravar a reunião. Verifique as condições da reunião; se o problema continuar, contacte o suporte.';

    // Cobre falhas temporárias e erros de configuração (worker não configurado, origem dos callbacks inválida).
    public const UNREACHABLE = 'A Mida não conseguiu estabelecer ligação ao serviço da reunião. Se o problema persistir, contacte o suporte.';

    public const GENERIC = 'Não foi possível concluir a reunião. Tente novamente ou contacte o suporte.';

    /**
     * Ordem: o mais específico primeiro. «Captação … bloqueada: autorização …
     * por aprovar» é uma recusa de entrada, não de gravação.
     *
     * @var array<string, string>
     */
    private const PATTERNS = [
        '/informação prévia|avisos dos (convidados|participantes)|uncovered_participant|declaração do organizador/iu' => self::COVERAGE,
        '/admission not verified|authority (denied|unavailable)|autoridade|autoriza|pré-captação|meeting_not_active|organizer_authority|not admitted|waiting_room/iu' => self::ADMISSION,
        '/record(ing)? (refused|denied|failed)|grava(ção|r) (foi )?recusad|unexpected_provider_capture|captação recusada|recording_permission/iu' => self::RECORDING,
        '/não respondeu|não configurado|não foi confirmada|creation requires reconciliation|recall no longer has bot|recall unavailable|não criou o bot|geração diferente|origem pública dos callbacks/iu' => self::UNREACHABLE,
    ];

    public static function reason(MidaMeeting $meeting): ?string
    {
        if ($meeting->status !== MidaMeeting::STATUS_FAILED) {
            return null;
        }

        // Só erros em texto: os recibos JSON (minutes_retry, …) também usam kind=error.
        $text = MidaMeetingEvent::where('meeting_id', $meeting->id)->where('kind', 'error')
            ->where('text', 'not like', '{%')->latest('id')->value('text');

        if ($text === null) {
            // O envio parou antes do worker (MidaMeetingController::store): avisos por verificar.
            return MeetingInformation::summary($meeting)['ready'] ? self::GENERIC : self::COVERAGE;
        }

        return self::classify((string) $text);
    }

    public static function classify(string $text): string
    {
        foreach (self::PATTERNS as $pattern => $sentence) {
            if (preg_match($pattern, $text)) {
                return $sentence;
            }
        }

        return self::GENERIC;
    }
}
