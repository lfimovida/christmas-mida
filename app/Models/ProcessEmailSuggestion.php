<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-100456 — o resultado da triagem de um email da caixa sem processo: «este
 * email parece do processo X» (pending) até a dona o confirmar (o email é
 * ligado ao processo, como no «Ligar a um processo») ou rejeitar. Nunca liga
 * sozinho. Ver App\Services\ProcessEmail\EmailTriage.
 *
 * Só ids, números e códigos: o assunto, o remetente, o prompt e a resposta do
 * modelo nunca são guardados aqui.
 */
class ProcessEmailSuggestion extends Model
{
    public const STATUS_NONE = 'none';
    public const STATUS_PENDING = 'pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_FAILED = 'failed';

    /** 1.ª fase sozinha (um sinal inequívoco), ou o modelo. */
    public const SOURCE_RULES = 'rules';
    public const SOURCE_LLM = 'llm';

    /**
     * O porquê de uma sugestão: uma lista FECHADA (o modelo escolhe um código,
     * nunca escreve texto que se guarde). Código => o que a dona lê.
     */
    public const REASONS = [
        'sender_is_holder'   => 'o remetente é o titular',
        'holder_named'       => 'o nome do titular aparece no email',
        'bank_of_process'    => 'é de um banco contactado neste processo',
        'subject_topic'      => 'o assunto fala deste processo',
        'other'              => 'semelhança com o processo',
    ];

    protected $guarded = [];

    protected $casts = [
        'likelihood'  => 'integer',
        'confidence'  => 'integer',
        'decided_at'  => 'datetime',
    ];

    public static function reasonLabel(?string $reason): string
    {
        return self::REASONS[$reason] ?? self::REASONS['other'];
    }
}
